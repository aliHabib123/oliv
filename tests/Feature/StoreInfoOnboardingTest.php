<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\FinishController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ChoosesTemplate;
use Tests\TestCase;

class StoreInfoOnboardingTest extends TestCase
{
    use ChoosesTemplate;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Test Store',
            'status' => 'active',
            'shopify_shop_domain' => 'mystore.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
        ]);
        $this->seedConfig($this->tenant);
    }

    public function test_show_requires_signed_url(): void
    {
        $this->get(route('onboarding.store-info.show', $this->tenant))->assertForbidden();
    }

    public function test_show_redirects_to_shopify_when_not_connected(): void
    {
        $this->tenant->update(['shopify_admin_token' => null]);

        $this->get(StoreInfoController::signedShowUrl($this->tenant))
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify');
    }

    public function test_show_renders(): void
    {
        $this->get(StoreInfoController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Add your store info');
    }

    public function test_save_persists_info_and_completes_onboarding(): void
    {
        $this->post(StoreInfoController::signedSaveUrl($this->tenant), [
            'contact' => ['email' => 'shop@example.com', 'phone' => '+97150000000'],
            'social_media' => ['instagram' => 'https://instagram.com/shop'],
            'static_pages' => ['privacy_policy' => 'https://shop.com/privacy'],
        ])->assertRedirectContains('/onboarding/'.$this->tenant->id.'/finish');

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config;
        $this->assertSame('shop@example.com', $config['contact']['email']);
        $this->assertSame('https://instagram.com/shop', $config['social_media']['instagram']);
        $this->assertSame('https://shop.com/privacy', $config['static_pages']['privacy_policy']);
        $this->assertArrayHasKey('completed_at', $config['onboarding']);
    }

    public function test_save_allows_skipping_all_fields(): void
    {
        $this->post(StoreInfoController::signedSaveUrl($this->tenant), [])
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/finish');

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config;
        $this->assertArrayHasKey('completed_at', $config['onboarding']);
    }

    public function test_save_rejects_invalid_email_and_url(): void
    {
        $this->from(StoreInfoController::signedShowUrl($this->tenant))
            ->post(StoreInfoController::signedSaveUrl($this->tenant), [
                'contact' => ['email' => 'not-an-email'],
                'social_media' => ['facebook' => 'not-a-url'],
            ])
            ->assertSessionHasErrors(['contact.email', 'social_media.facebook']);
    }

    public function test_save_rejects_page_links_that_are_not_https(): void
    {
        $this->from(StoreInfoController::signedShowUrl($this->tenant))
            ->post(StoreInfoController::signedSaveUrl($this->tenant), [
                'static_pages' => ['privacy_policy' => 'http://shop.com/privacy', 'about_us' => 'ftp://shop.com/about', 'return_policy' => 'https://shop.com/returns'],
            ])
            ->assertSessionHasErrors([
                'static_pages.privacy_policy' => 'Use a secure link that starts with https://.',
                'static_pages.about_us' => 'Use a secure link that starts with https://.',
            ])
            ->assertSessionDoesntHaveErrors(['static_pages.return_policy']);

        $this->assertSame(['onboarding' => ['template' => ['preset_id' => 1]]], AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config);
    }

    public function test_finish_requires_signed_url(): void
    {
        $this->get(route('onboarding.finish.show', $this->tenant))->assertForbidden();
    }

    public function test_finish_renders_completion(): void
    {
        $this->seedConfig($this->tenant->id, ['basic' => ['app_name' => 'Cela Vogue']]);

        $this->get(FinishController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee("You're all set", false)
            ->assertSee('Cela Vogue');
    }
}
