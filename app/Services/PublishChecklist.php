<?php

namespace App\Services;

use App\Enums\AppStatus;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Rules\AppImage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * The "Ready to publish" checklist (card 5.4): what a client must have done before we build their
 * app. When every line is done and the app is still Setting up, promoteIfReady() moves it to Ready
 * to publish (through AppStatusChanger, which emails the owner) and tells staff.
 *
 * The check runs after every save that can tick a line (watch(): the client, its app settings,
 * home screen tabs and payment providers), so no path into a finished checklist is missed and
 * nothing happens on a page load. It never moves a status backwards or out of anything but
 * Setting up.
 */
class PublishChecklist
{
    /** Line keys in screen order. Store listing and Apple/Google invites join later (B28/B21). */
    public const LINES = ['shopify', 'payments', 'home_screen', 'branding', 'store_details', 'app_assets'];

    /** Client columns behind a line: saving one of these re-runs the check. */
    private const TENANT_FIELDS = ['shopify_shop_domain', 'shopify_admin_token', 'app_icon', 'app_splash'];

    public function __construct(private AppStatusChanger $changer, private StaffAlerts $alerts) {}

    /**
     * Each line in screen order; `missing` says in plain words what the client still has to do.
     *
     * @return list<array{key: string, label: string, done: bool, missing: string}>
     */
    public function lines(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config');
        $config = is_string($config) ? json_decode($config, true) : $config;
        $config = is_array($config) ? $config : [];
        $filled = fn (string $path): bool => is_string(Arr::get($config, $path)) && trim(Arr::get($config, $path)) !== '';

        $done = [
            'shopify' => filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token),
            // Card 6.2: tested with live keys. A pass is cleared when Test Mode changes, so a pass
            // with Test Mode off now was run against the provider's live service.
            'payments' => PaymentGateway::where('tenant_id', $tenant->id)
                ->where('is_enabled', true)
                ->where('is_test_mode', false)
                ->whereNotNull('connection_tested_at')
                ->exists(),
            'home_screen' => HomeTab::where('tenant_id', $tenant->id)
                ->where('is_default', true)
                ->where('status', 'active')
                ->whereNotNull('published_at')
                ->exists(),
            'branding' => $filled('basic.app_name') && $filled('basic.logo'),
            // Card 6.2: the store's name (the client's name), contact email and phone, plus the privacy policy (5.4).
            'store_details' => trim((string) $tenant->name) !== '' && $filled('contact.email') && $filled('contact.phone') && $filled('static_pages.privacy_policy'),
            // Card 6.1: the stored files themselves must pass the upload checks, not just be named.
            'app_assets' => AppImage::icon()->isValidStored($tenant, $tenant->app_icon) && AppImage::splash()->isValidStored($tenant, $tenant->app_splash),
        ];

        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => self::LABELS[$key],
            'done' => $done[$key],
            'missing' => self::MISSING[$key],
        ], self::LINES);
    }

    public function isComplete(Tenant $tenant): bool
    {
        foreach ($this->lines($tenant) as $line) {
            if (! $line['done']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Setting up + every line done → Ready to publish, owner emailed and staff told. The client row
     * is locked while it is decided, so two saves at once still make one change and one message.
     *
     * @return bool whether the status moved
     */
    public function promoteIfReady(int $tenantId): bool
    {
        return DB::transaction(function () use ($tenantId): bool {
            $tenant = Tenant::whereKey($tenantId)->lockForUpdate()->first();

            if ($tenant === null || $tenant->appStatus() !== AppStatus::SettingUp || ! $this->isComplete($tenant)) {
                return false;
            }

            if (! $this->changer->change($tenant, AppStatus::ReadyToPublish)) {
                return false;
            }

            $this->alerts->clientReadyToPublish($tenant);

            return true;
        });
    }

    /**
     * Re-run the check after a save that can tick a line, once the save is committed. The listeners
     * return nothing on purpose: a listener returning false would stop the model's own listeners.
     */
    public static function watch(): void
    {
        $check = function (?int $tenantId): void {
            if ($tenantId !== null) {
                DB::afterCommit(function () use ($tenantId): void {
                    // Runs inside whatever request saved (Shopify sign-in, a token refresh, a test
                    // button): its own save already succeeded, so a failure here is reported, not
                    // thrown. The next watched save tries again.
                    try {
                        app(self::class)->promoteIfReady($tenantId);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }
        };

        Tenant::saved(function (Tenant $tenant) use ($check): void {
            if ($tenant->wasChanged(self::TENANT_FIELDS)) {
                $check($tenant->id);
            }
        });
        AppConfiguration::saved(function (AppConfiguration $configuration) use ($check): void {
            $check($configuration->tenant_id);
        });
        HomeTab::saved(function (HomeTab $tab) use ($check): void {
            $check($tab->tenant_id);
        });
        PaymentGateway::saved(function (PaymentGateway $gateway) use ($check): void {
            $check($gateway->tenant_id);
        });
    }

    private const LABELS = [
        'shopify' => 'Shopify store connected',
        'payments' => 'A payment provider switched on and passing "Test connection" with live keys',
        'home_screen' => 'Home screen published',
        'branding' => 'App name and logo added',
        'store_details' => 'Contact email, phone and privacy policy added',
        'app_assets' => 'App icon and splash screen added',
    ];

    private const MISSING = [
        'shopify' => 'Connect your Shopify store so the app can show your products.',
        'payments' => 'Add a payment provider\'s live keys, turn Test Mode off, switch it on and press "Test connection".',
        'home_screen' => 'Publish your home screen so shoppers see it when they open the app.',
        'branding' => 'Add your app name and logo on Branding.',
        'store_details' => 'Add your contact email, phone number and a link to your privacy policy on Store details.',
        'app_assets' => 'Upload your app icon (a square PNG, at least 1024 px) and splash image (a square PNG, at least 960 px) on Branding.',
    ];
}
