<?php

namespace App\Services;

use App\Jobs\ResetClientStore;
use App\Models\AppConfiguration;
use App\Models\CardBrand;
use App\Models\InAppMessage;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use App\Services\Countries\ClientCountries;
use App\Services\Home\HomeTabCache;
use App\Services\LandingPages\LandingPageCache;
use App\Services\Overview\ClientOverview;
use App\Services\Overview\StaffOverview;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Setup\SetupChecklist;
use App\Services\Welcome\WelcomeScreens;
use App\Support\Onboarding\OnboardingLink;
use App\Support\StoredImage;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Card 6.6: "Reset store". Deletes everything the client set up or collected (home tabs, welcome
 * screens, landing pages, branding and uploaded files, categories, payment providers, Firebase
 * files, the store connection and its webhooks, devices, shoppers, carts and checkouts, app
 * status) so the client starts again at step 1 of onboarding.
 *
 * Kept: the client itself (name, app key, contact details, template), its plan and add-ons, and
 * its users (the owner's login and the team), and (card 10.9) its store listing and pictures,
 * which belong to the business.
 *
 * The client's owner asks for it on Store details while the app isn't live in a store; staff may at any
 * time from the Client form. It runs as one queued job (ResetClientStore) and staff are told.
 */
class ClientStoreReset
{
    /** A request this old that never finished counts as lost: the client may ask again. */
    public const PENDING_MINUTES = 30;

    /**
     * Client tables wiped, children before the rows they point at (shopify_orders_mapping,
     * payment_transactions and checkout_sessions have no cascading foreign keys).
     */
    public const TABLES = [
        'shopify_orders_mapping',
        'payment_transactions',
        'checkout_sessions',
        'checkout_events',
        'cart_events',
        'carts',
        'customer_wishlist_items',
        'customer_tokens',
        'known_customers',
        'device_tokens',
        'push_sends',
        'shopper_data_requests',
        'payment_test_runs',
        'payment_gateways',
        'sign_in_settings',
        'country_settings',
        'card_brands',
        'landing_pages',
        'in_app_messages',
        'home_tabs',
        'app_configurations',
    ];

    /** Per-client folders on the public disk ("home-screen/5"), removed whole. */
    public const CLIENT_FOLDERS = ['home-screen', 'welcome-screens', 'landing-pages', InAppMessage::IMAGE_DIRECTORY, 'app-settings', Tenant::APP_ASSETS_DIRECTORY];

    /** Shared upload folders a client's own file may sit in directly (logo, payment image, card logos). */
    private const SHARED_FOLDERS = ['app-settings', 'card-brands'];

    /**
     * Client columns emptied, besides the store connection (CommerceProvider::connectionColumns());
     * the app status goes through AppStatusChanger.
     */
    private const CLEARED_COLUMNS = [
        'home_layout' => null,
        'intro_config' => null,
        'welcome_screens' => null,
        'welcome_screens_draft' => null,
        'welcome_screens_draft_saved_at' => null,
        'welcome_screens_published_at' => null,
        'timezone' => Tenant::DEFAULT_TIMEZONE,
        'languages' => null,
        'default_language' => null,
        'store_languages' => null,
        'firebase_service_account' => null,
        'firebase_android_config' => null,
        'firebase_ios_config' => null,
        'app_icon' => null,
        'app_splash' => null,
        'app_splash_color' => null,
    ];

    public function __construct(
        private CommerceManager $commerce,
        private AppStatusChanger $appStatus,
        private StaffAlerts $staffAlerts,
    ) {}

    /** Staff always; the client's owner until the app is live on either platform (card 10.4). Never while a reset is running. */
    public static function mayRequest(?User $user, Tenant $tenant): bool
    {
        if ($user === null || $tenant->storeResetPending()) {
            return false;
        }

        if ($user->hasRole('super_admin')) {
            return true;
        }

        return OnboardingLink::isOwner($user, $tenant) && ! $tenant->hasLivePlatform();
    }

    /**
     * Marks the reset as asked for and queues it. False when it may not run now (see mayRequest(),
     * checked again under a lock so two clicks queue one reset).
     */
    public function request(Tenant $tenant, User $user): bool
    {
        $queued = DB::transaction(function () use ($tenant, $user): bool {
            $locked = Tenant::query()->lockForUpdate()->find($tenant->id);

            if (! $locked instanceof Tenant || ! self::mayRequest($user, $locked)) {
                return false;
            }

            $locked->forceFill(['store_reset_requested_at' => now()])->save();

            return true;
        });

        if ($queued) {
            Log::info('Client store reset requested', ['tenant_id' => $tenant->id, 'user_id' => $user->id]);
            ResetClientStore::dispatch($tenant->id, $user->id);
            $tenant->refresh();
        }

        return $queued;
    }

    /**
     * Runs the reset (ResetClientStore). Safe to run again: a second run finds nothing left.
     *
     * @return array{removed: array<string, int>, problems: list<string>}
     */
    public function reset(Tenant $tenant, ?User $requestedBy = null): array
    {
        $problems = [];
        $store = $this->storeOf($tenant, $problems);

        // The store first, while its credentials are still here: YottoCode's webhooks go. If the
        // reset then fails for good, ResetClientStore::failed() registers them again.
        if ($store !== null && filled($tenant->shopify_shop_domain)) {
            try {
                $store->deregisterWebhooks();
            } catch (\Throwable $exception) {
                Log::warning('Client store reset: webhooks not removed from the store', ['tenant_id' => $tenant->id, 'error' => $exception->getMessage()]);
                $problems[] = sprintf('Remove YottoCode\'s webhooks (orders, checkouts) from the store %s; the store did not accept the request.', $tenant->shopify_shop_domain);
            }
        }

        $files = $this->ownSharedFiles($tenant);
        $firebaseAccount = $tenant->firebase_service_account;
        $cleared = [...array_fill_keys($store?->connectionColumns() ?? [], null), ...self::CLEARED_COLUMNS];

        $removed = [];
        $committed = false;

        try {
            DB::transaction(function () use ($tenant, $cleared, &$removed, &$committed): void {
                // First of the after-commit callbacks, so it runs even when a later one (e.g. the
                // client's model deleting its old app icon) throws once the data is already gone.
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                foreach (self::TABLES as $table) {
                    $count = DB::table($table)->where('tenant_id', $tenant->id)->delete();

                    if ($count > 0) {
                        $removed[$table] = $count;
                    }
                }

                $tenant->forceFill([...$cleared, 'store_reset_requested_at' => null])->save();
                $this->appStatus->restart($tenant);
            });
        } catch (\Throwable $exception) {
            if (! $committed) {
                throw $exception;
            }

            Log::error('Client store reset: after-commit step failed', ['tenant_id' => $tenant->id, 'error' => $exception->getMessage()]);
            $problems[] = "A step that runs once the data is deleted failed ({$exception->getMessage()}); check that the client's uploaded files are gone.";
        }

        // Committed, and the client is free to start onboarding again: nothing below may throw, or
        // the job would retry and run the reset again over what they set up since. A step that
        // fails is left to staff in the alert.
        $this->cleanUp($tenant, $problems, fn () => $this->deleteFiles($tenant, $files),
            sprintf('Delete the client\'s uploaded files by hand (folders %s, each with /%d); removing them failed', implode(', ', self::CLIENT_FOLDERS), $tenant->id));
        $this->cleanUp($tenant, $problems, fn () => $this->forgetCaches($tenant, is_array($firebaseAccount) ? $firebaseAccount : null),
            'Clear the application cache (php artisan cache:clear) so the app stops showing the old content; clearing it failed');

        try {
            $this->staffAlerts->clientStoreReset($tenant, $requestedBy, $removed, $problems);
        } catch (\Throwable $exception) {
            Log::error('Client store reset: staff not told', ['tenant_id' => $tenant->id, 'removed' => $removed, 'problems' => $problems, 'error' => $exception->getMessage()]);
        }

        return ['removed' => $removed, 'problems' => $problems];
    }

    /**
     * The client's commerce platform; null (and, with a store connected, a problem for staff) when
     * YottoCode doesn't support it, so the rest of the reset still runs.
     *
     * @param  list<string>  $problems
     */
    private function storeOf(Tenant $tenant, array &$problems): ?CommerceProvider
    {
        try {
            return $this->commerce->forTenant($tenant);
        } catch (UnsupportedFeatureException $exception) {
            Log::warning('Client store reset: commerce platform not supported', ['tenant_id' => $tenant->id, 'platform' => $tenant->commercePlatform()]);

            if (filled($tenant->shopify_shop_domain)) {
                $problems[] = sprintf('Disconnect the store %s by hand (remove YottoCode\'s webhooks and clear the connection on the Client form); its platform "%s" is not supported.', $tenant->shopify_shop_domain, $tenant->commercePlatform());
            }

            return null;
        }
    }

    /** @param  list<string>  $problems */
    private function cleanUp(Tenant $tenant, array &$problems, Closure $step, string $problem): void
    {
        try {
            $step();
        } catch (\Throwable $exception) {
            Log::error('Client store reset: clean-up step failed', ['tenant_id' => $tenant->id, 'error' => $exception->getMessage()]);
            $problems[] = "{$problem}: {$exception->getMessage()}.";
        }
    }

    /** Lets the client ask again after a reset that could not run. */
    public function abandon(int $tenantId): void
    {
        Tenant::query()->whereKey($tenantId)->update(['store_reset_requested_at' => null]);
    }

    /**
     * The client's uploads that sit directly in a shared folder (logo, payment options image, card
     * logos). Files in the client's own folders go with the folder.
     *
     * @return list<string>
     */
    private function ownSharedFiles(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->first()?->config ?? [];

        $paths = [
            $config['basic']['logo'] ?? null,
            $config['ecommerce']['payment_options_image'] ?? null,
            ...CardBrand::where('tenant_id', $tenant->id)->pluck('image')->all(),
        ];

        return array_values(array_unique(array_filter($paths, function (mixed $path) use ($tenant): bool {
            if (! is_string($path) || $path === '' || StoredImage::isUrl($path)) {
                return false;
            }

            $parts = explode('/', $path);

            return in_array($parts[0], self::SHARED_FOLDERS, true)
                && array_intersect($parts, ['', '.', '..']) === []
                // Another client's own folder is never touched.
                && ! (count($parts) > 2 && ctype_digit($parts[1]) && (int) $parts[1] !== $tenant->id);
        })));
    }

    /** @param  list<string>  $files */
    private function deleteFiles(Tenant $tenant, array $files): void
    {
        $disk = Storage::disk(StoredImage::DISK);

        foreach (self::CLIENT_FOLDERS as $folder) {
            $disk->deleteDirectory($folder.'/'.$tenant->id);
        }

        $files = array_diff($files, $files === [] ? [] : $this->filesUsedByOthers());

        foreach ($files as $path) {
            $disk->delete($path);
        }
    }

    /**
     * Shared-folder files other clients still point at (e.g. settings staff copied), which stay.
     * Read after this client's rows are gone.
     *
     * @return list<string>
     */
    private function filesUsedByOthers(): array
    {
        $used = CardBrand::whereNotNull('image')->pluck('image')->all();

        foreach (AppConfiguration::query()->select(['id', 'config'])->lazyById() as $configuration) {
            $config = $configuration->config ?? [];
            $used[] = $config['basic']['logo'] ?? null;
            $used[] = $config['ecommerce']['payment_options_image'] ?? null;
        }

        return array_values(array_filter($used, 'is_string'));
    }

    /** @param  array<string, mixed>|null  $firebaseAccount */
    private function forgetCaches(Tenant $tenant, ?array $firebaseAccount): void
    {
        HomeTabCache::forgetTenant($tenant->id);
        LandingPageCache::forgetTenant($tenant->id);
        WelcomeScreens::forget($tenant->id);
        ClientOverview::forgetLiveContent($tenant->id);
        // Card 8.2: the reset deletes settings, tabs and providers with direct queries (no model
        // events), so the Setup statuses worked out earlier in this request are dropped here.
        SetupChecklist::forget($tenant->id);
        CachingCommerceProvider::forget($tenant);
        Cache::forget(PaymentGateway::settingsCacheKey($tenant->id));
        ClientCountries::forget($tenant->id);

        if ($firebaseAccount !== null) {
            Cache::forget(FirebaseMessaging::tokenCacheKey($tenant->id, $firebaseAccount));
        }

        StaffOverview::forget();
    }
}
