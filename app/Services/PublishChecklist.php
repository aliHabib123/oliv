<?php

namespace App\Services;

use App\Enums\AppStatus;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\PaymentGateway;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use Illuminate\Support\Facades\DB;

/**
 * Setting up → Ready to publish (card 5.4). When every step of the client's Setup list is done
 * (SetupChecklist::readyToPublish(), card 8.2) and the app is still Setting up, promoteIfReady()
 * moves it to Ready to publish (through AppStatusChanger, which emails the owner) and tells staff.
 *
 * The check runs after every save that can finish a step (watch(): the client, its app settings,
 * home screen tabs and payment providers), so no path into a finished list is missed and nothing
 * happens on a page load. It never moves a status backwards or out of anything but Setting up.
 */
class PublishChecklist
{
    /** Client columns behind a Setup step: saving one of these re-runs the check. */
    private const TENANT_FIELDS = [
        'name',
        'shopify_shop_domain',
        'shopify_admin_token',
        'app_icon',
        'app_splash',
        'firebase_service_account',
        'firebase_android_config',
        'firebase_ios_config',
        'firebase_invited_at',
        // Card 10.2: the store account invites (StoreAccount::columns()).
        'apple_invited_at',
        'apple_invite_accepted_at',
        'apple_invite_problem',
        'google_invited_at',
        'google_invite_accepted_at',
        'google_invite_problem',
    ];

    public function __construct(
        private AppStatusChanger $changer,
        private StaffAlerts $alerts,
        private SetupChecklist $setup,
    ) {}

    public function isComplete(Tenant $tenant): bool
    {
        return $this->setup->readyToPublish($tenant);
    }

    /**
     * Setting up + every step done → Ready to publish, owner emailed and staff told. The client row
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
     * Re-run the check after a save that can finish a step, once the save is committed. The
     * listeners return nothing on purpose: a listener returning false would stop the model's own
     * listeners.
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
                SetupChecklist::forget($tenant->id);
                $check($tenant->id);
            }
        });
        AppConfiguration::saved(function (AppConfiguration $configuration) use ($check): void {
            SetupChecklist::forget($configuration->tenant_id);
            $check($configuration->tenant_id);
        });
        HomeTab::saved(function (HomeTab $tab) use ($check): void {
            SetupChecklist::forget($tab->tenant_id);
            $check($tab->tenant_id);
        });
        PaymentGateway::saved(function (PaymentGateway $gateway) use ($check): void {
            SetupChecklist::forget($gateway->tenant_id);
            $check($gateway->tenant_id);
        });
        SignInSettings::saved(function (SignInSettings $settings) use ($check): void {
            SetupChecklist::forget($settings->tenant_id);
            $check($settings->tenant_id);
        });
        // A removed tab or provider can undo a step; nothing to promote, only forget.
        HomeTab::deleted(fn (HomeTab $tab) => SetupChecklist::forget($tab->tenant_id));
        PaymentGateway::deleted(fn (PaymentGateway $gateway) => SetupChecklist::forget($gateway->tenant_id));
    }
}
