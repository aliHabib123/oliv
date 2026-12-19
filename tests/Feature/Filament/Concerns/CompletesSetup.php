<?php

namespace Tests\Feature\Filament\Concerns;

use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\PaymentGateway;
use App\Models\SignInSettings;
use App\Models\Tenant;
use Tests\Support\FakesFirebase;
use Tests\Support\StoresAppAssets;

/**
 * Card 8.2: puts a client through each step of its Setup list (SetupChecklist), the way the
 * wizard and the portal pages save it. Needs Storage::fake('public') for the icon and splash.
 */
trait CompletesSetup
{
    use FakesFirebase;
    use StoresAppAssets;

    protected function connectShopify(Tenant $tenant): void
    {
        $tenant->update(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_token']);
    }

    protected function settings(Tenant $tenant, array $config): void
    {
        $configuration = AppConfiguration::firstOrCreate(['tenant_id' => $tenant->id], ['config' => []]);
        $configuration->update(['config' => array_replace_recursive($configuration->config ?? [], $config)]);
    }

    protected function chooseTemplate(Tenant $tenant): void
    {
        $this->settings($tenant, ['onboarding' => ['template' => ['preset_id' => 1]]]);
    }

    /** App name, logo and both colours: what the wizard's Branding step saves. */
    protected function brandingBasics(Tenant $tenant): void
    {
        $this->settings($tenant, ['basic' => [
            'app_name' => 'Acme',
            'logo' => 'app-settings/logo.png',
            'primary_color' => '#112233',
            'secondary_color' => '#445566',
        ]]);
    }

    protected function chooseCategories(Tenant $tenant): void
    {
        $this->settings($tenant, ['categories' => ['collection_ids' => ['gid://shopify/Collection/1']]]);
    }

    protected function storeDetails(Tenant $tenant): void
    {
        $this->settings($tenant, [
            'contact' => ['email' => 'hello@acme.test', 'phone' => '+971500000000'],
            'static_pages' => ['privacy_policy' => 'https://acme.test/privacy'],
        ]);
    }

    protected function gatewayThatPassed(Tenant $tenant, bool $enabled = true): PaymentGateway
    {
        $gateway = PaymentGateway::updateOrCreate(
            ['tenant_id' => $tenant->id, 'gateway_type' => 'tabby'],
            ['is_enabled' => $enabled, 'is_test_mode' => false, 'config' => ['public_key' => 'pk_live_public', 'secret_key' => 'sk_live_secret']],
        );
        $gateway->forceFill(['connection_tested_at' => now()])->save();

        return $gateway;
    }

    protected function connectFirebase(Tenant $tenant): void
    {
        $tenant->forceFill([
            'firebase_service_account' => self::serviceAccount(),
            'firebase_android_config' => self::googleServicesJson(),
            'firebase_ios_config' => self::googleServiceInfoPlist(),
        ])->save();
    }

    /** Card 10.2: the client invited YottoCode to both store accounts and staff accepted both invites. */
    protected function acceptStoreInvites(Tenant $tenant): void
    {
        $tenant->forceFill([
            'apple_invited_at' => now(), 'apple_invite_accepted_at' => now(),
            'google_invited_at' => now(), 'google_invite_accepted_at' => now(),
        ])->save();
    }

    /** Card 8.11: the client saved the Analytics page (on, with their GA4 property id). */
    protected function chooseAnalytics(Tenant $tenant, bool $enabled = true): void
    {
        $this->settings($tenant, ['analytics' => ['enabled' => $enabled, 'ga4_property_id' => $enabled ? '123456789' : null]]);
    }

    /** Card 8.12: the client saved Sign-in options for a store without its own sign-in (email only). */
    protected function chooseSignIn(Tenant $tenant): void
    {
        SignInSettings::for($tenant)->forceFill(['store_hosted_sign_in' => false, 'store_checked_at' => now(), 'saved_at' => now()])->save();
    }

    /**
     * Publishes the client's Home screen: the Home, and (card 8.8) a tab for each top-level category they
     * chose, so it is done in either Home layout.
     */
    protected function publishHome(Tenant $tenant): void
    {
        HomeTab::create(['tenant_id' => $tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active', 'sections' => []]);

        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config');
        $chosen = (is_string($config) ? json_decode($config, true) : $config)['categories']['collection_ids'] ?? [];

        foreach ($chosen as $index => $gid) {
            HomeTab::create(['tenant_id' => $tenant->id, 'category_handle' => 'category-'.($index + 1), 'category_gid' => $gid,
                'name' => 'Category '.($index + 1), 'status' => 'active', 'sections' => []]);
        }
    }

    /** The five critical steps: the rest of the portal opens. */
    protected function completeCriticalSetup(Tenant $tenant): void
    {
        $this->connectShopify($tenant);
        $this->chooseTemplate($tenant);
        $this->brandingBasics($tenant);
        $this->appAssets($tenant);
        $this->chooseCategories($tenant);
        $this->storeDetails($tenant);
    }

    /** Every step: the app is ready to publish. */
    protected function completeSetup(Tenant $tenant): void
    {
        $this->completeCriticalSetup($tenant);
        $this->gatewayThatPassed($tenant);
        $this->connectFirebase($tenant);
        $this->acceptStoreInvites($tenant);
        $this->chooseAnalytics($tenant);
        $this->chooseSignIn($tenant);
        $this->publishHome($tenant);
    }
}
