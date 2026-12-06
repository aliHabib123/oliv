<?php

namespace App\Services;

use App\Enums\AppStatus;
use App\Jobs\ResetClientStore;
use App\Models\AppConfiguration;
use App\Models\CardBrand;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Home\HomeTabCache;
use App\Services\LandingPages\LandingPageCache;
use App\Services\Overview\ClientOverview;
use App\Services\Overview\StaffOverview;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Welcome\WelcomeScreens;
use App\Support\Onboarding\OnboardingLink;
use App\Support\StoredImage;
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
 * its users (the owner's login and the team).
 *
 * The client's owner asks for it on Store details while the app isn't Live; staff may at any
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
        'card_brands',
        'landing_pages',
        'home_tabs',
        'app_configurations',
    ];

    /** Per-client folders on the public disk ("home-screen/5"), removed whole. */
    public const CLIENT_FOLDERS = ['home-screen', 'welcome-screens', 'landing-pages', 'app-settings', Tenant::APP_ASSETS_DIRECTORY];

    /** Shared upload folders a client's own file may sit in directly (logo, payment image, card logos). */
    private const SHARED_FOLDERS = ['app-settings', 'card-brands'];

    /** Client columns emptied; the app status goes through AppStatusChanger. */
    private const CLEARED_COLUMNS = [
        'shopify_shop_domain' => null,
        'shopify_storefront_token' => null,
        'shopify_admin_token' => null,
        'shopify_client_id' => null,
        'shopify_client_secret' => null,
        'shopify_admin_token_expires_at' => null,
        'shopify_admin_refresh_token' => null,
        'shopify_connected_at' => null,
        'home_layout' => null,
        'intro_config' => null,
        'welcome_screens' => null,
        'welcome_screens_draft' => null,
        'welcome_screens_draft_saved_at' => null,
        'welcome_screens_published_at' => null,
        'timezone' => Tenant::DEFAULT_TIMEZONE,
        'languages' => null,
        'default_language' => null,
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

    /** Staff always; the client's owner until the app is Live. Never while a reset is running. */
    public static function mayRequest(?User $user, Tenant $tenant): bool
    {
        if ($user === null || $tenant->storeResetPending()) {
            return false;
        }

        if ($user->hasRole('super_admin')) {
            return true;
        }

        return OnboardingLink::isOwner($user, $tenant) && $tenant->appStatus() !== AppStatus::Live;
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

        // The store first, while its credentials are still here: YottoCode's webhooks go.
        if (filled($tenant->shopify_shop_domain)) {
            try {
                $this->commerce->forTenant($tenant)->deregisterWebhooks();
            } catch (\Throwable $exception) {
                Log::warning('Client store reset: webhooks not removed from the store', ['tenant_id' => $tenant->id, 'error' => $exception->getMessage()]);
                $problems[] = sprintf('Remove YottoCode\'s webhooks (orders, checkouts) from the Shopify store %s; the store did not accept the request.', $tenant->shopify_shop_domain);
            }
        }

        $files = $this->ownSharedFiles($tenant);
        $firebaseAccount = $tenant->firebase_service_account;

        $removed = DB::transaction(function () use ($tenant): array {
            $removed = [];

            foreach (self::TABLES as $table) {
                $count = DB::table($table)->where('tenant_id', $tenant->id)->delete();

                if ($count > 0) {
                    $removed[$table] = $count;
                }
            }

            $tenant->forceFill([...self::CLEARED_COLUMNS, 'store_reset_requested_at' => null])->save();
            $this->appStatus->restart($tenant);

            return $removed;
        });

        $this->deleteFiles($tenant, $files);
        $this->forgetCaches($tenant, is_array($firebaseAccount) ? $firebaseAccount : null);

        $this->staffAlerts->clientStoreReset($tenant, $requestedBy, $removed, $problems);

        return ['removed' => $removed, 'problems' => $problems];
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
        CachingCommerceProvider::forget($tenant);
        Cache::forget("payment_settings:{$tenant->id}");

        if ($firebaseAccount !== null) {
            Cache::forget(FirebaseMessaging::tokenCacheKey($tenant->id, $firebaseAccount));
        }

        foreach ([StaffOverview::CLIENTS_KEY, StaffOverview::FUNNEL_KEY, StaffOverview::ATTENTION_KEY] as $key) {
            Cache::forget($key);
        }
    }
}
