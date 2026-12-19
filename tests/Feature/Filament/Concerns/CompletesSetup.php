<?php

namespace Tests\Feature\Filament\Concerns;

use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;
use Tests\Support\FakesFirebase;

/**
 * Card 8.2: puts a client through each step of its Setup list (SetupChecklist), the way the
 * wizard and the portal pages save it. Needs Storage::fake('public') for the icon and splash.
 */
trait CompletesSetup
{
    use FakesFirebase;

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

    /** A valid icon and splash stored on the disk (card 6.1: the files themselves are checked). */
    protected function appAssets(Tenant $tenant): void
    {
        Storage::disk('public')->put($icon = $tenant->appAssetsFolder().'/icon.png', AppAssetsSettingsTest::png(1024, 1024));
        Storage::disk('public')->put($splash = $tenant->appAssetsFolder().'/splash.png', AppAssetsSettingsTest::png(960, 960, 'alpha'));

        $tenant->forceFill(['app_icon' => $icon, 'app_splash' => $splash])->save();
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

    protected function publishHome(Tenant $tenant): void
    {
        HomeTab::create(['tenant_id' => $tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active', 'sections' => []]);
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
        $this->publishHome($tenant);
    }
}
