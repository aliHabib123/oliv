<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Widgets\ClientPublishChecklist;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppStatusChanged;
use App\Services\AppStatusChanger;
use App\Services\Overview\StaffOverview;
use App\Services\PublishChecklist;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 5.4: the client's "Ready to publish" checklist on their Overview (and on the staff Client
 * form), and the automatic Setting up → Ready to publish move that tells staff, once.
 */
class PublishChecklistTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
        $this->staff = $this->makeStaff();
    }

    /** @return array<string, bool> line key => done */
    private function states(?Tenant $tenant = null): array
    {
        $lines = app(PublishChecklist::class)->lines(($tenant ?? $this->tenant)->fresh());

        return array_column($lines, 'done', 'key');
    }

    private function connectShopify(Tenant $tenant): void
    {
        $tenant->update(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_token']);
    }

    private function gatewayThatPassed(Tenant $tenant, bool $enabled = true): PaymentGateway
    {
        $gateway = PaymentGateway::updateOrCreate(
            ['tenant_id' => $tenant->id, 'gateway_type' => 'tabby'],
            ['is_enabled' => $enabled, 'is_test_mode' => false, 'config' => ['public_key' => 'pk_live_public', 'secret_key' => 'sk_live_secret']],
        );
        $gateway->forceFill(['connection_tested_at' => now()])->save();

        return $gateway;
    }

    private function publishHome(Tenant $tenant): void
    {
        HomeTab::create(['tenant_id' => $tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active', 'sections' => []]);
    }

    private function settings(Tenant $tenant, array $config): void
    {
        $configuration = AppConfiguration::firstOrCreate(['tenant_id' => $tenant->id], ['config' => []]);
        $configuration->update(['config' => array_replace_recursive($configuration->config ?? [], $config)]);
    }

    private function brandingAndStoreDetails(Tenant $tenant): void
    {
        $this->settings($tenant, [
            'basic' => ['app_name' => 'Acme', 'logo' => 'app-settings/logo.png'],
            'contact' => ['email' => 'hello@acme.test', 'phone' => '+971500000000'],
            'static_pages' => ['privacy_policy' => 'https://acme.test/privacy'],
        ]);
    }

    /** A valid icon and splash stored on the disk (card 6.1: the files themselves are checked). */
    private function appAssets(Tenant $tenant): void
    {
        Storage::disk('public')->put($icon = $tenant->appAssetsFolder().'/icon.png', AppAssetsSettingsTest::png(1024, 1024));
        Storage::disk('public')->put($splash = $tenant->appAssetsFolder().'/splash.png', AppAssetsSettingsTest::png(960, 960, 'alpha'));

        $tenant->forceFill(['app_icon' => $icon, 'app_splash' => $splash])->save();
    }

    /** Every line but the app icon and splash. */
    private function allButAppAssets(Tenant $tenant): void
    {
        $this->connectShopify($tenant);
        $this->gatewayThatPassed($tenant);
        $this->publishHome($tenant);
        $this->brandingAndStoreDetails($tenant);
    }

    public function test_a_new_client_has_every_line_missing(): void
    {
        $this->assertSame(array_fill_keys(PublishChecklist::LINES, false), $this->states());
    }

    public function test_shopify_needs_the_store_and_its_access(): void
    {
        $this->tenant->update(['shopify_shop_domain' => 'acme.myshopify.com']);
        $this->assertFalse($this->states()['shopify']);

        $this->connectShopify($this->tenant);
        $this->assertTrue($this->states()['shopify']);
    }

    public function test_payments_need_a_switched_on_provider_that_passed_test_connection_with_live_keys(): void
    {
        $gateway = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'config' => ['public_key' => 'pk_test_public', 'secret_key' => 'sk_test_secret'],
        ]);
        $this->assertFalse($this->states()['payments'], 'saved keys alone are not enough');

        // Card 6.2: a pass in Test Mode (sandbox) is not enough.
        $gateway->forceFill(['connection_tested_at' => now()])->save();
        $this->assertTrue($gateway->fresh()->is_test_mode);
        $this->assertFalse($this->states()['payments'], 'a sandbox pass does not count');

        $gateway->update(['is_test_mode' => false, 'config' => ['public_key' => 'pk_live_public', 'secret_key' => 'sk_live_secret']]);
        $this->assertFalse($this->states()['payments'], 'live keys not tested yet');

        $gateway->forceFill(['connection_tested_at' => now()])->save();
        $this->assertTrue($this->states()['payments']);

        // Back to Test Mode clears the live pass.
        $gateway->update(['is_test_mode' => true]);
        $this->assertFalse($this->states()['payments']);
        $gateway->update(['is_test_mode' => false]);
        $this->assertFalse($this->states()['payments'], 'the earlier live pass is gone; test again');
        $gateway->forceFill(['connection_tested_at' => now()])->save();

        $gateway->update(['is_enabled' => false]);
        $this->assertFalse($this->states()['payments'], 'a provider that is switched off takes no payments');
    }

    public function test_a_passed_test_only_counts_for_the_keys_and_mode_it_was_run_with(): void
    {
        $gateway = $this->gatewayThatPassed($this->tenant);

        // Saving the same keys (an empty optional field included) keeps it.
        $gateway->update(['config' => ['secret_key' => 'sk_live_secret', 'public_key' => 'pk_live_public', 'merchant_code' => null], 'display_name' => 'Pay later']);
        $this->assertNotNull($gateway->fresh()->connection_tested_at);

        $gateway->update(['config' => ['public_key' => 'pk_live_public', 'secret_key' => 'sk_live_other']]);
        $this->assertNull($gateway->fresh()->connection_tested_at);

        $gateway = $this->gatewayThatPassed($this->tenant);
        $gateway->update(['is_test_mode' => true]);
        $this->assertNull($gateway->fresh()->connection_tested_at);
    }

    public function test_the_test_connection_button_records_a_pass(): void
    {
        $gateway = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'config' => ['public_key' => 'pk_test_public', 'secret_key' => 'sk_test_secret'],
        ]);
        $this->actingAs($this->owner);

        Http::fake(['api.tabby.ai/*' => Http::response(['payments' => []])]);
        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->callAction('testConnection')
            ->assertNotified('Connection OK');
        $this->assertTrue($gateway->fresh()->passedConnectionTest());
        $this->assertFalse($this->states()['payments'], 'card 6.2: a sandbox pass does not count');

        // Live keys with Test Mode off, tested again.
        $gateway->fresh()->update(['is_test_mode' => false, 'config' => ['public_key' => 'pk_live_public', 'secret_key' => 'sk_live_secret']]);
        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->callAction('testConnection')
            ->assertNotified('Connection OK');
        $this->assertTrue($gateway->fresh()->passedConnectionTest());
        $this->assertTrue($this->states()['payments']);
    }

    public function test_the_payments_list_says_whether_a_pass_was_with_live_keys(): void
    {
        $gateway = $this->gatewayThatPassed($this->tenant);
        $this->actingAs($this->owner);

        Livewire::test(ListPaymentGateways::class)->assertSee('Passed with live keys on');

        // Back in Test Mode (which clears the pass), then a sandbox pass.
        $gateway->update(['is_test_mode' => true]);
        $gateway->forceFill(['connection_tested_at' => now()])->save();
        Livewire::test(ListPaymentGateways::class)->assertSee('Test again with live keys before you publish.');
    }

    public function test_test_keys_with_test_mode_off_fail_and_do_not_count(): void
    {
        $gateway = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'is_test_mode' => false,
            'config' => ['public_key' => 'pk_test_public', 'secret_key' => 'sk_test_secret'],
        ]);
        $this->actingAs($this->owner);

        Http::fake();
        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->callAction('testConnection')
            ->assertNotified('Connection failed');
        Http::assertNothingSent();
        $this->assertFalse($this->states()['payments']);
    }

    public function test_a_failed_test_connection_clears_an_earlier_pass(): void
    {
        // A live key while Test Mode is on fails before any call to the provider.
        $gateway = $this->gatewayThatPassed($this->tenant);
        $gateway->forceFill(['is_test_mode' => true, 'config' => ['public_key' => 'pk_test_public', 'secret_key' => 'sk_live_secret'], 'connection_tested_at' => now()])->save();
        $this->actingAs($this->owner);

        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->callAction('testConnection')
            ->assertNotified('Connection failed');
        $this->assertFalse($gateway->fresh()->passedConnectionTest());
        $this->assertFalse($this->states()['payments']);
    }

    public function test_home_screen_needs_a_published_default_tab(): void
    {
        HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active', 'published_at' => null]);
        $this->assertFalse($this->states()['home_screen'], 'a draft is not published');

        HomeTab::where('tenant_id', $this->tenant->id)->first()->update(['published_at' => now()]);
        $this->assertTrue($this->states()['home_screen']);
    }

    public function test_branding_needs_the_app_name_and_logo(): void
    {
        $this->settings($this->tenant, ['basic' => ['app_name' => 'Acme']]);
        $this->assertFalse($this->states()['branding']);

        $this->settings($this->tenant, ['basic' => ['logo' => 'app-settings/logo.png']]);
        $this->assertTrue($this->states()['branding']);
    }

    public function test_store_details_need_the_store_name_contact_email_phone_and_privacy_policy(): void
    {
        $this->settings($this->tenant, ['contact' => ['email' => 'hello@acme.test'], 'static_pages' => ['privacy_policy' => 'https://acme.test/privacy']]);
        $this->assertFalse($this->states()['store_details'], 'card 6.2: the phone is needed too');

        $this->settings($this->tenant, ['contact' => ['phone' => '  ']]);
        $this->assertFalse($this->states()['store_details'], 'a blank phone is no phone');

        $this->settings($this->tenant, ['contact' => ['phone' => '+971500000000']]);
        $this->assertTrue($this->states()['store_details']);

        $this->settings($this->tenant, ['contact' => ['email' => '']]);
        $this->assertFalse($this->states()['store_details'], 'the email is still needed');
        $this->settings($this->tenant, ['contact' => ['email' => 'hello@acme.test']]);

        $this->tenant->forceFill(['name' => ' '])->save();
        $this->assertFalse($this->states()['store_details'], 'the store needs a name');
    }

    public function test_app_assets_need_the_icon_and_the_splash(): void
    {
        Storage::disk('public')->put($icon = $this->tenant->appAssetsFolder().'/icon.png', AppAssetsSettingsTest::png(1024, 1024));
        $this->tenant->forceFill(['app_icon' => $icon])->save();
        $this->assertFalse($this->states()['app_assets']);

        $this->appAssets($this->tenant);
        $this->assertTrue($this->states()['app_assets']);
    }

    /** Card 6.1: a named file that is gone or fails the upload checks doesn't count. */
    public function test_app_assets_need_a_valid_icon_and_splash_on_the_disk(): void
    {
        $this->appAssets($this->tenant);
        $disk = Storage::disk('public');

        $disk->put($this->tenant->app_splash, AppAssetsSettingsTest::png(1080, 1920));
        $this->assertFalse($this->states()['app_assets'], 'splash not square');

        $disk->put($this->tenant->app_splash, AppAssetsSettingsTest::png(960, 960));
        $disk->put($this->tenant->app_icon, AppAssetsSettingsTest::png(512, 512));
        $this->assertFalse($this->states()['app_assets'], 'icon too small');

        $disk->put($this->tenant->app_icon, AppAssetsSettingsTest::png(1024, 1024, 'alpha'));
        $this->assertFalse($this->states()['app_assets'], 'icon with transparency');

        $disk->delete($this->tenant->app_icon);
        $this->assertFalse($this->states()['app_assets'], 'icon file gone');

        $disk->put($this->tenant->app_icon, AppAssetsSettingsTest::png(1024, 1024));
        $this->assertTrue($this->states()['app_assets']);
    }

    public function test_a_client_with_an_invalid_splash_is_not_moved_to_ready_to_publish(): void
    {
        $this->allButAppAssets($this->tenant);
        Storage::disk('public')->put($icon = $this->tenant->appAssetsFolder().'/icon.png', AppAssetsSettingsTest::png(1024, 1024));
        Storage::disk('public')->put($splash = $this->tenant->appAssetsFolder().'/small-splash.png', AppAssetsSettingsTest::png(400, 400));
        $this->tenant->forceFill(['app_icon' => $icon, 'app_splash' => $splash])->save();

        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());

        // A new upload always gets a new file name, so the save re-runs the check.
        $this->appAssets($this->tenant->fresh());
        $this->assertSame(AppStatus::ReadyToPublish, $this->tenant->fresh()->appStatus());
    }

    public function test_the_owner_sees_the_checklist_with_a_link_to_each_page(): void
    {
        $this->publishHome($this->tenant);
        $this->actingAs($this->owner);

        $this->get('/admin')->assertOk()->assertSee('Ready to publish')->assertSee('1 of 6 done');

        Livewire::test(ClientPublishChecklist::class)
            ->assertSee('Home screen published')
            ->assertSee('Upload your app icon')
            ->assertSee('Connect Shopify')
            ->assertSee(PaymentGatewayResource::getUrl('index'))
            ->assertSee(HomeScreen::getUrl())
            ->assertSee(Branding::getUrl())
            ->assertSee(StoreDetails::getUrl())
            ->assertSee('/onboarding/'.$this->tenant->id.'/shopify', false)
            ->assertDontSee('Publish your home screen');

        // Card 6.1: the icon and splash line leads to Branding, where the client uploads them.
        $this->assertSame(Branding::getUrl(), ClientPublishChecklist::link('app_assets', $this->tenant)['url']);
    }

    public function test_an_editor_sees_the_checklist_without_links_to_pages_they_cannot_open(): void
    {
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->settings($this->tenant, ['onboarding' => ['completed_at' => now()->toIso8601String()]]);
        $this->actingAs($editor);

        Livewire::test(ClientPublishChecklist::class)
            ->assertSee('Shopify store connected')
            ->assertDontSee(Branding::getUrl())
            ->assertDontSee(PaymentGatewayResource::getUrl('index'))
            ->assertDontSee('/onboarding/', false);

        $this->assertNull(ClientPublishChecklist::link('app_assets', $this->tenant));
    }

    public function test_once_onboarding_is_complete_only_the_owner_gets_the_shopify_link(): void
    {
        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        $this->settings($this->tenant, ['onboarding' => ['completed_at' => now()->toIso8601String()]]);

        $this->actingAs($admin);
        Livewire::test(ClientPublishChecklist::class)->assertSee(Branding::getUrl())->assertDontSee('/onboarding/', false);

        $this->actingAs($this->owner);
        Livewire::test(ClientPublishChecklist::class)->assertSee('/onboarding/'.$this->tenant->id.'/shopify', false);
    }

    public function test_staff_overview_has_no_client_checklist(): void
    {
        $this->actingAs($this->staff);

        $this->get('/admin')->assertOk()->assertDontSee('of 6 done')->assertDontSee('Send us your app icon');
    }

    public function test_the_checklist_is_hidden_once_the_app_is_live(): void
    {
        app(AppStatusChanger::class)->change($this->tenant, AppStatus::Live);
        $this->actingAs($this->owner);

        $this->get('/admin')->assertOk()->assertSee('Your app')->assertDontSee('of 6 done');
    }

    public function test_staff_see_the_checklist_on_the_client_form(): void
    {
        $this->connectShopify($this->tenant);
        $this->actingAs($this->staff);

        $this->get(EditTenant::getUrl(['record' => $this->tenant]))
            ->assertOk()
            ->assertSee('Shopify store connected')
            ->assertSee('data-line="shopify" data-state="done"', false)
            ->assertSee('data-line="app_assets" data-state="missing"', false);
    }

    public function test_the_last_line_moves_setting_up_to_ready_to_publish_and_tells_staff_once(): void
    {
        Notification::fake();
        $this->allButAppAssets($this->tenant);
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());

        $this->appAssets($this->tenant);

        $this->assertSame(AppStatus::ReadyToPublish, $this->tenant->fresh()->appStatus());
        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
        Notification::assertSentTo($this->staff, DatabaseNotification::class, fn (DatabaseNotification $notification): bool => $notification->data['title'] === 'App ready to publish'
            && str_contains($notification->data['body'], 'Acme'));
        Notification::assertNotSentTo($this->owner, DatabaseNotification::class);

        // Later saves don't send anything again.
        $this->settings($this->tenant, ['basic' => ['app_name' => 'Acme Store']]);
        $this->gatewayThatPassed($this->tenant);
        $this->appAssets($this->tenant->fresh());
        $this->assertFalse(app(PublishChecklist::class)->promoteIfReady($this->tenant->id));

        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
    }

    public function test_a_real_staff_notification_lands_in_the_panel(): void
    {
        $this->allButAppAssets($this->tenant);
        $this->appAssets($this->tenant);

        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertSame(0, $this->owner->notifications()->count());
        $this->assertStringContainsString('App ready to publish', $this->staff->notifications()->first()->data['title']);
    }

    public function test_any_line_can_be_the_last_one(): void
    {
        Notification::fake();
        $this->appAssets($this->tenant);
        $this->connectShopify($this->tenant);
        $this->publishHome($this->tenant);
        $this->brandingAndStoreDetails($this->tenant);
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());

        // The payment test is the last line here.
        $this->gatewayThatPassed($this->tenant);

        $this->assertSame(AppStatus::ReadyToPublish, $this->tenant->fresh()->appStatus());
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
    }

    public function test_saving_store_details_in_the_portal_can_finish_the_checklist(): void
    {
        Notification::fake();
        $this->connectShopify($this->tenant);
        $this->gatewayThatPassed($this->tenant);
        $this->publishHome($this->tenant);
        $this->appAssets($this->tenant);
        $this->settings($this->tenant, ['basic' => ['app_name' => 'Acme', 'logo' => 'app-settings/logo.png']]);
        $this->actingAs($this->owner);

        Livewire::test(StoreDetails::class)
            ->set('data.contact.email', 'hello@acme.test')
            ->set('data.contact.phone', '+971500000000')
            ->set('data.static_pages.privacy_policy', 'https://acme.test/privacy')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(AppStatus::ReadyToPublish, $this->tenant->fresh()->appStatus());
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
    }

    public function test_a_failing_check_does_not_break_the_save_and_the_next_save_retries(): void
    {
        Notification::fake();
        $this->allButAppAssets($this->tenant);
        $real = app(PublishChecklist::class);
        $this->app->instance(PublishChecklist::class, new class($real) extends PublishChecklist
        {
            public function __construct(private PublishChecklist $real) {}

            public function promoteIfReady(int $tenantId): bool
            {
                throw new \RuntimeException('Mail server down');
            }
        });
        Exceptions::fake();

        $this->appAssets($this->tenant);

        Exceptions::assertReported(fn (\RuntimeException $e): bool => $e->getMessage() === 'Mail server down');
        $this->assertNotNull($this->tenant->fresh()->app_icon, 'the save itself went through');
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());

        // The next watched save runs the check again.
        $this->app->instance(PublishChecklist::class, $real);
        $this->settings($this->tenant, ['basic' => ['app_name' => 'Acme Store']]);
        $this->assertSame(AppStatus::ReadyToPublish, $this->tenant->fresh()->appStatus());
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
    }

    public function test_only_setting_up_moves_and_never_backwards(): void
    {
        Notification::fake();

        foreach ([AppStatus::Building, AppStatus::NeedsAction, AppStatus::Live] as $status) {
            $tenant = Tenant::create(['name' => 'Client '.$status->value, 'status' => 'active']);
            app(AppStatusChanger::class)->change($tenant, $status, 'Send us your invite.');

            $this->allButAppAssets($tenant);
            $this->appAssets($tenant);

            $this->assertSame($status, $tenant->fresh()->appStatus());
        }

        Notification::assertNotSentTo($this->staff, DatabaseNotification::class);
    }

    public function test_staff_saving_the_client_form_does_not_undo_the_move(): void
    {
        Notification::fake();
        $this->allButAppAssets($this->tenant);
        $this->actingAs($this->staff);
        $form = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertSet('data.app_status', 'setting_up');

        // The checklist completes while the form is open; saving it leaves the status picker as it opened.
        $this->appAssets($this->tenant);
        $form->call('save')->assertHasNoFormErrors();

        $this->assertSame(AppStatus::ReadyToPublish, $this->tenant->fresh()->appStatus());
        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);

        // A status staff do pick still applies.
        $form->set('data.app_status', 'building')->call('save')->assertHasNoFormErrors();
        $this->assertSame(AppStatus::Building, $this->tenant->fresh()->appStatus());
    }

    public function test_staff_see_a_ready_client_in_clients_needing_attention(): void
    {
        $this->allButAppAssets($this->tenant);
        $this->appAssets($this->tenant);

        $reasons = collect(app(StaffOverview::class)->needingAttention())->firstWhere('id', $this->tenant->id)['reasons'] ?? [];

        $this->assertContains('ready', array_column($reasons, 'key'));
    }

    public function test_each_client_has_its_own_checklist_and_move(): void
    {
        Notification::fake();
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $otherOwner = $this->makeClient($other);

        $this->allButAppAssets($other);
        $this->appAssets($other);

        $this->assertSame(AppStatus::ReadyToPublish, $other->fresh()->appStatus());
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
        $this->assertSame(array_fill_keys(PublishChecklist::LINES, false), $this->states());
        Notification::assertNotSentTo($this->owner, AppStatusChanged::class);
        Notification::assertSentToTimes($otherOwner, AppStatusChanged::class, 1);

        // Each client's Overview shows its own lines only.
        $this->actingAs($this->owner);
        Livewire::test(ClientPublishChecklist::class)
            ->assertSee('0 of 6 done')
            ->assertSee('data-line="shopify" data-state="missing"', false)
            ->assertDontSee('/onboarding/'.$other->id.'/', false);

        $this->actingAs($otherOwner);
        Livewire::test(ClientPublishChecklist::class)->assertSee('Everything is in place');
    }
}
