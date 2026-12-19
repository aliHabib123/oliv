<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Enums\HomeLayoutMode;
use App\Filament\Guides\Guide;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Pages\Setup;
use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Home\StarterHome;
use App\Services\Home\TopLevelTabs;
use App\Services\Overview\StaffOverview;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use App\Support\Onboarding\OnboardingLink;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 8.2: the client's Setup list. One numbered list in the order it must be done, what "done"
 * means for each step (SetupChecklist), which step is current and which are locked, the Setup page
 * and its buttons, and landing on Setup after signing in.
 */
class SetupChecklistTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();
        $this->holdOnSetup();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
    }

    /** @return array<string, array<string, mixed>> step key => step */
    private function steps(): array
    {
        // Some tests change files on the disk directly, which no save reports.
        SetupChecklist::forget($this->tenant->id);

        return array_column(app(SetupChecklist::class)->steps($this->tenant->fresh()), null, 'key');
    }

    private function stepStatus(string $key): SetupStatus
    {
        return $this->steps()[$key]['status'];
    }

    private function current(): ?string
    {
        foreach ($this->steps() as $key => $step) {
            if ($step['current']) {
                return $key;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function locked(): array
    {
        return array_keys(array_filter($this->steps(), fn (array $step): bool => $step['locked']));
    }

    private function completeOnboarding(): void
    {
        $this->settings($this->tenant, ['onboarding' => ['completed_at' => now()->toIso8601String()]]);
    }

    // ---- Order ----

    public function test_steps_are_numbered_in_the_order_they_must_be_done(): void
    {
        $steps = app(SetupChecklist::class)->steps($this->tenant);

        $this->assertSame(
            ['shopify', 'template', 'branding', 'categories', 'store_details', 'payments', 'firebase', 'app_stores', 'analytics', 'sign_in', 'home_screen'],
            array_column($steps, 'key'),
        );
        $this->assertSame(range(1, 11), array_column($steps, 'number'));
        $this->assertSame([true, true, true, true, true, false, false, false, false, false, false], array_column($steps, 'critical'));

        foreach ($steps as $step) {
            $this->assertNotSame('', $step['title']);
            $this->assertNotSame('', $step['what']);
            $this->assertNotSame('', $step['why']);
            $this->assertGreaterThan(0, $step['minutes']);
        }
    }

    public function test_a_new_client_starts_at_connect_your_store_with_everything_after_it_locked(): void
    {
        $this->assertSame('shopify', $this->current());
        $this->assertSame(['template', 'branding', 'categories', 'store_details', 'payments', 'firebase', 'app_stores', 'analytics', 'sign_in', 'home_screen'], $this->locked());
        $this->assertSame(['done' => 0, 'total' => 11], app(SetupChecklist::class)->progress($this->tenant));
    }

    public function test_each_critical_step_opens_the_next_one(): void
    {
        $this->connectShopify($this->tenant);
        $this->assertSame('template', $this->current());
        $this->assertSame(['branding', 'categories', 'store_details', 'payments', 'firebase', 'app_stores', 'analytics', 'sign_in', 'home_screen'], $this->locked());

        $this->chooseTemplate($this->tenant);
        $this->assertSame('branding', $this->current());

        $this->brandingBasics($this->tenant);
        $this->appAssets($this->tenant);
        $this->assertSame('categories', $this->current());

        $this->chooseCategories($this->tenant);
        $this->assertSame('store_details', $this->current());
        $this->assertFalse(app(SetupChecklist::class)->criticalComplete($this->tenant->fresh()));

        $this->storeDetails($this->tenant);
        $this->assertTrue(app(SetupChecklist::class)->criticalComplete($this->tenant->fresh()));
        $this->assertSame('payments', $this->current());
        $this->assertSame([], $this->locked());
    }

    public function test_before_publish_steps_open_together_and_in_any_order(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->publishHome($this->tenant);
        $this->connectFirebase($this->tenant);
        $this->acceptStoreInvites($this->tenant);
        $this->chooseAnalytics($this->tenant);
        $this->chooseSignIn($this->tenant);

        $this->assertSame('payments', $this->current());
        $this->assertFalse(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));

        $this->gatewayThatPassed($this->tenant);

        $this->assertNull($this->current());
        $this->assertTrue(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));
        $this->assertSame(['done' => 11, 'total' => 11], app(SetupChecklist::class)->progress($this->tenant->fresh()));
    }

    public function test_a_step_done_out_of_order_shows_done_not_locked(): void
    {
        $this->connectShopify($this->tenant);
        $this->chooseCategories($this->tenant);
        $this->gatewayThatPassed($this->tenant);

        $steps = $this->steps();
        $this->assertSame(SetupStatus::Done, $steps['categories']['status']);
        $this->assertFalse($steps['categories']['locked']);
        $this->assertSame(SetupStatus::Done, $steps['payments']['status']);
        $this->assertFalse($steps['payments']['locked']);
        $this->assertSame('template', $this->current());
        $this->assertTrue($steps['branding']['locked']);
    }

    // ---- Done rules ----

    public function test_connect_your_store_needs_the_store_and_its_access(): void
    {
        $this->tenant->update(['shopify_shop_domain' => 'acme.myshopify.com']);
        $this->assertSame(SetupStatus::NeedsAttention, $this->stepStatus('shopify'));
        $this->assertStringContainsString('no longer connected', $this->steps()['shopify']['missing']);

        $this->connectShopify($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('shopify'));
        $this->assertNull($this->steps()['shopify']['missing']);
    }

    public function test_industry_and_template_needs_a_chosen_template(): void
    {
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('template'));

        $this->chooseTemplate($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('template'));
    }

    public function test_branding_needs_name_logo_colours_icon_and_splash(): void
    {
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('branding'));

        // What the wizard's Branding step saves: started, not finished.
        $this->brandingBasics($this->tenant);
        $this->assertSame(SetupStatus::NeedsAttention, $this->stepStatus('branding'));
        $this->assertSame('Still missing: app icon, splash screen.', $this->steps()['branding']['missing']);

        $this->appAssets($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('branding'));

        // An icon that is named but not a valid file on the disk does not count (card 6.1).
        Storage::disk('public')->put($this->tenant->appAssetsFolder().'/small.png', AppAssetsSettingsTest::png(100, 100));
        $this->tenant->forceFill(['app_icon' => $this->tenant->appAssetsFolder().'/small.png'])->save();
        $this->assertSame('Still missing: app icon.', $this->steps()['branding']['missing']);
    }

    public function test_branding_without_colours_is_not_done(): void
    {
        $this->settings($this->tenant, ['basic' => ['app_name' => 'Acme', 'logo' => 'app-settings/logo.png']]);
        $this->appAssets($this->tenant);

        $this->assertSame(SetupStatus::NeedsAttention, $this->stepStatus('branding'));
        $this->assertSame('Still missing: primary colour, secondary colour.', $this->steps()['branding']['missing']);
    }

    public function test_top_level_categories_need_at_least_one_category(): void
    {
        $this->settings($this->tenant, ['categories' => ['collection_ids' => []]]);
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('categories'));

        $this->chooseCategories($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('categories'));
    }

    public function test_store_details_need_contact_email_phone_and_privacy_policy(): void
    {
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('store_details'));

        $this->settings($this->tenant, ['contact' => ['email' => 'hello@acme.test']]);
        $this->assertSame(SetupStatus::NeedsAttention, $this->stepStatus('store_details'));
        $this->assertSame('Still missing: phone number, privacy policy link.', $this->steps()['store_details']['missing']);

        $this->storeDetails($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('store_details'));
    }

    public function test_store_details_skipped_in_the_wizard_need_attention(): void
    {
        $this->completeOnboarding();

        $this->assertSame(SetupStatus::NeedsAttention, $this->stepStatus('store_details'));
    }

    public function test_payments_need_a_switched_on_provider_passing_test_connection_with_live_keys(): void
    {
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('payments'));

        $gateway = $this->gatewayThatPassed($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('payments'));

        $gateway->forceFill(['connection_tested_at' => null])->save();
        $this->assertSame(SetupStatus::NeedsAttention, $this->stepStatus('payments'));

        $gateway->forceFill(['connection_tested_at' => now(), 'is_test_mode' => true])->save();
        $this->assertSame(SetupStatus::NeedsAttention, $this->stepStatus('payments'));

        $gateway->forceFill(['is_test_mode' => false, 'is_enabled' => false])->save();
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('payments'));
    }

    public function test_firebase_waits_for_yottocode_after_the_invite_and_is_done_when_staff_save_the_files(): void
    {
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('firebase'));

        $this->tenant->forceFill(['firebase_invited_at' => now()])->save();
        $this->assertSame(SetupStatus::Waiting, $this->stepStatus('firebase'));
        $this->assertStringContainsString('We\'re connecting your Firebase project', $this->steps()['firebase']['missing']);

        // Staff saved the key but not the app files yet: still ours to finish.
        $this->tenant->forceFill(['firebase_invited_at' => null, 'firebase_service_account' => self::serviceAccount()])->save();
        $this->assertSame(SetupStatus::Waiting, $this->stepStatus('firebase'));

        $this->connectFirebase($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('firebase'));
    }

    public function test_a_step_waiting_for_yottocode_is_never_the_current_step(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->gatewayThatPassed($this->tenant);
        $this->tenant->forceFill(['firebase_invited_at' => now(), 'apple_invited_at' => now(), 'google_invited_at' => now()])->save();

        $this->assertSame('sign_in', $this->current());
        $this->chooseSignIn($this->tenant);
        $this->assertSame('home_screen', $this->current());

        $this->publishHome($this->tenant);
        $this->assertNull($this->current());
        $this->assertFalse(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()), 'waiting is not done');
    }

    public function test_the_client_tells_us_they_invited_yottocode_and_staff_are_told(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $staff = $this->makeStaff();
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('wire:click="markFirebaseInvited"', false)
            ->assertSee('I&#039;ve invited YottoCode', false)
            ->assertSee(e(Guide::Firebase->url()), false);

        Livewire::test(Setup::class)->call('markFirebaseInvited')->assertNotified('Thanks, we\'ll take it from here');

        $this->assertNotNull($invitedAt = $this->tenant->fresh()->firebase_invited_at);
        $this->assertSame(SetupStatus::Waiting, $this->stepStatus('firebase'));
        $this->assertSame(1, $staff->notifications()->count());
        $this->assertStringContainsString('Firebase invite', $staff->notifications()->first()->data['title']);

        // Pressing again (a stale page) changes nothing.
        $this->travel(1)->days();
        Livewire::test(Setup::class)->call('markFirebaseInvited');
        $this->assertEquals($invitedAt, $this->tenant->fresh()->firebase_invited_at);
        $this->assertSame(1, $staff->notifications()->count());

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('data-step="firebase" data-state="waiting"', false)
            ->assertSee('Waiting for YottoCode')
            ->assertDontSee('wire:click="markFirebaseInvited"', false);
    }

    public function test_two_invites_at_once_record_one_date_and_tell_staff_once(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $staff = $this->makeStaff();
        $this->actingAs($this->owner);

        // This page still shows the button; meanwhile another tab's press already went through.
        $page = Livewire::test(Setup::class);
        DB::table('tenants')->where('id', $this->tenant->id)->update(['firebase_invited_at' => now()->subMinute()]);

        $page->call('markFirebaseInvited');

        $this->assertSame(0, $staff->notifications()->count());
        $this->assertTrue($this->tenant->fresh()->firebase_invited_at->lt(now()));
    }

    public function test_staff_see_clients_waiting_on_their_firebase_invite(): void
    {
        $this->tenant->forceFill(['firebase_invited_at' => now()])->save();

        $reasons = collect(app(StaffOverview::class)->needingAttention())->firstWhere('id', $this->tenant->id)['reasons'] ?? [];
        $this->assertContains('firebase', array_column($reasons, 'key'));

        $this->connectFirebase($this->tenant);
        $this->app->forgetScopedInstances();

        $reasons = collect(app(StaffOverview::class)->needingAttention())->firstWhere('id', $this->tenant->id)['reasons'] ?? [];
        $this->assertNotContains('firebase', array_column($reasons, 'key'));
    }

    public function test_the_invite_button_needs_the_critical_steps_and_an_owner_or_admin(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(Setup::class)->call('markFirebaseInvited');
        $this->assertNull($this->tenant->fresh()->firebase_invited_at, 'locked until the critical steps are done');

        $this->completeCriticalSetup($this->tenant);
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);
        Livewire::test(Setup::class)->call('markFirebaseInvited')->assertForbidden();
        $this->assertNull($this->tenant->fresh()->firebase_invited_at);
    }

    public function test_home_screen_needs_a_published_default_tab(): void
    {
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('home_screen'));

        $this->publishHome($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('home_screen'));
    }

    public function test_one_home_needs_the_home_published(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $this->chooseCategories($this->tenant);
        HomeTab::create(['tenant_id' => $this->tenant->id, 'category_handle' => 'women', 'category_gid' => 'gid://shopify/Collection/1', 'name' => 'Women', 'status' => 'active', 'sections' => []]);

        // A published category tab doesn't count: shoppers see the one Home.
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('home_screen'));
        $this->assertSame('Publish your Home screen.', $this->steps()['home_screen']['missing']);

        HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active', 'sections' => []]);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('home_screen'));
    }

    public function test_a_home_per_category_needs_every_top_level_category_published(): void
    {
        // Card 8.8: the same rule and the same categories as the editor (TopLevelTabs, HomeLayoutSwitch::contentPublished()).
        // The store's menu has Women and Men; the client also chose Kids, since removed from the store.
        app(CommerceManager::class)->extend('fake', fn () => new FakeCommerceProvider(categories: [
            new Category('m1', 'Women', 'gid://shopify/Collection/1', 'women'),
            new Category('m2', 'Men', 'gid://shopify/Collection/2', 'men'),
        ]));
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::PerCategory, 'commerce_platform' => 'fake']);
        $this->settings($this->tenant, ['categories' => ['collection_ids' => ['gid://shopify/Collection/1', 'gid://shopify/Collection/2', 'gid://shopify/Collection/3']]]);
        HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active', 'sections' => []]);
        $tab = fn (string $handle, int $number, array $extra = []) => HomeTab::create(['tenant_id' => $this->tenant->id, 'category_handle' => $handle,
            'category_gid' => 'gid://shopify/Collection/'.$number, 'name' => ucfirst($handle), 'status' => 'active', 'sections' => [], ...$extra]);

        // The Home alone isn't enough.
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('home_screen'));
        $this->assertSame('Publish the Home screen of each top-level category.', $this->steps()['home_screen']['missing']);

        $tab('women', 1);
        // A tab that is only a draft, or published but hidden, doesn't count.
        $men = $tab('men', 2, ['status' => 'inactive', 'published_at' => null]);
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('home_screen'));
        $men->forceFill(['published_at' => now()])->save();
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('home_screen'));

        // Kids, no longer in the store, doesn't keep the step open once the store was read (the editor does).
        $men->forceFill(['status' => 'active'])->save();
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('home_screen'));
        app(TopLevelTabs::class)->for($this->tenant->fresh());
        $this->assertSame(SetupStatus::Done, $this->stepStatus('home_screen'));
    }

    public function test_the_wizard_resumes_from_the_same_rules(): void
    {
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/shopify', OnboardingLink::resume($this->tenant));

        $this->connectShopify($this->tenant);
        $this->assertStringContainsString('/template', OnboardingLink::resume($this->tenant->fresh()));

        $this->chooseTemplate($this->tenant);
        $this->assertStringContainsString('/branding', OnboardingLink::resume($this->tenant->fresh()));

        $this->brandingBasics($this->tenant);
        $this->chooseCategories($this->tenant);
        $this->assertStringContainsString('/store-info', OnboardingLink::resume($this->tenant->fresh()));
    }

    public function test_a_template_picked_on_branding_finishes_the_template_step(): void
    {
        // The wizard was finished before a template was ever chosen: the step's button opens Branding.
        $this->connectShopify($this->tenant);
        $this->completeOnboarding();
        $this->actingAs($this->owner);
        $this->assertSame(SetupStatus::ToDo, $this->stepStatus('template'));
        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');
        $this->assertSame(Branding::getUrl(), $steps['template']['action']['url']);
        $this->assertSame('Choose a template', $steps['template']['action']['label']);

        $theme = Theme::default();
        $preset = Preset::query()->availableForTheme($theme->id)->orderBy('id')->firstOrFail();

        Livewire::test(Branding::class)
            ->mountAction([
                TestAction::make('changeTemplate')->schemaComponent('app-template', 'form'),
                TestAction::make('useTemplate')->arguments(['preset' => $preset->id]),
            ])
            ->assertMountedActionModalSee('Use the '.$preset->name.' template?')
            ->callMountedAction()
            ->assertNotified('Template changed to '.$preset->name);

        // Saved exactly as the sign-up Template step saves it.
        $this->assertSame($preset->id, app(StarterHome::class)->chosenPreset($this->tenant->fresh())?->id);
        $this->assertSame(SetupStatus::Done, $this->stepStatus('template'));
        $this->assertTrue(HomeTab::where('tenant_id', $this->tenant->id)->default()->whereNotNull('published_at')->exists());
    }

    public function test_the_template_picker_reads_templates_once_however_many_there_are(): void
    {
        $this->actingAs($this->owner);
        $presetQueries = function (): int {
            $count = 0;
            DB::listen(function ($query) use (&$count): void {
                if (str_contains($query->sql, '"presets"') || str_contains($query->sql, '"app_configurations"')) {
                    $count++;
                }
            });

            Livewire::test(Branding::class)
                ->mountAction(TestAction::make('changeTemplate')->schemaComponent('app-template', 'form'))
                ->assertMountedActionModalSee('Use ');

            DB::getEventDispatcher()->forget(QueryExecuted::class);

            return $count;
        };

        $presetQueries(); // the first visit creates the client's settings row
        $before = $presetQueries();

        // Three more templates in one industry: still the same number of queries.
        $preset = Preset::query()->availableForTheme(Theme::default()->id)->firstOrFail();
        foreach (range(1, 3) as $i) {
            $preset->replicate()->fill(['name' => 'Extra '.$i])->save();
        }

        $this->assertSame($before, $presetQueries());
    }

    public function test_the_template_picker_loads_every_industrys_templates_in_one_query_per_render(): void
    {
        $this->actingAs($this->owner);
        $templateQueries = 0;
        DB::listen(function ($query) use (&$templateQueries): void {
            if (str_contains($query->sql, 'from "presets"')) {
                $templateQueries++;
            }
        });

        Livewire::test(Branding::class)
            ->mountAction(TestAction::make('changeTemplate')->schemaComponent('app-template', 'form'));

        // Card 8.4: the page itself reads no templates; the open picker reads them once.
        $this->assertSame(1, $templateQueries);
    }

    // ---- Setup page ----

    public function test_the_owner_sees_the_numbered_list_with_the_current_step_highlighted(): void
    {
        $this->actingAs($this->owner);

        $response = $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Set up your app')
            ->assertSee('0 of 11 steps done')
            ->assertSee('5 steps left before you can edit the rest of your app.')
            ->assertSeeInOrder(['Connect your store', 'Industry and template', 'Branding', 'Top-level categories', 'Store details', 'Payments', 'Add YottoCode to your Firebase project', 'Analytics', 'Google and Apple sign-in', 'Publish your Home screen'])
            ->assertSee('data-step="shopify" data-state="to_do" data-current="true" aria-current="step"', false)
            ->assertSee('data-step="template" data-state="locked"', false)
            ->assertSee('data-step="payments" data-state="locked"', false)
            ->assertSee('About 2 min');

        // One button for the current step, which opens the wizard's first step; the others are locked.
        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, '/onboarding/'.$this->tenant->id.'/'));
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/shopify?expires=', $html);
        // Ten locked steps, and (card 10.9) the optional Store listing, which waits with them but isn't a step.
        $this->assertSame(11, substr_count($html, 'Opens when'));
    }

    public function test_critical_step_buttons_open_the_wizard_steps_while_onboarding_is_open(): void
    {
        $this->connectShopify($this->tenant);
        $this->chooseTemplate($this->tenant);
        $this->actingAs($this->owner);

        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');

        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/shopify?', $steps['shopify']['action']['url']);
        $this->assertSame('Reconnect your store', $steps['shopify']['action']['label']);
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/template?', $steps['template']['action']['url']);
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/branding?', $steps['branding']['action']['url']);
        $this->assertNull($steps['categories']['action'], 'locked steps have no button');

        // Started but not finished: the wizard's Branding step has every part, icon and splash too.
        $this->brandingBasics($this->tenant);
        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/branding?', $steps['branding']['action']['url']);
        $this->assertSame('Finish branding', $steps['branding']['action']['label']);

        $this->appAssets($this->tenant);
        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/categories?', $steps['categories']['action']['url']);
        $this->assertNull($steps['store_details']['action']);

        $this->chooseCategories($this->tenant);
        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/store-info?', $steps['store_details']['action']['url']);
    }

    public function test_after_onboarding_the_buttons_open_the_portal_pages(): void
    {
        $this->completeSetup($this->tenant);
        $this->completeOnboarding();
        $this->actingAs($this->owner);

        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');

        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/shopify?', $steps['shopify']['action']['url']);
        $this->assertSame(Branding::getUrl(), $steps['template']['action']['url']);
        $this->assertSame(Branding::getUrl(), $steps['branding']['action']['url']);
        $this->assertSame(StoreDetails::getUrl(), $steps['categories']['action']['url']);
        $this->assertSame(StoreDetails::getUrl(), $steps['store_details']['action']['url']);
        $this->assertSame(PaymentGatewayResource::getUrl('index'), $steps['payments']['action']['url']);
        $this->assertStringContainsString('guide=firebase', $steps['firebase']['action']['url']);
        $this->assertTrue($steps['firebase']['action']['external']);
        $this->assertSame(HomeScreen::getUrl(), $steps['home_screen']['action']['url']);

        // Only the owner may connect a different store once onboarding is finished.
        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        $this->actingAs($admin);
        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');
        $this->assertNull($steps['shopify']['action']);
        $this->assertSame(Branding::getUrl(), $steps['branding']['action']['url']);
    }

    public function test_an_editor_sees_the_list_without_buttons_they_cannot_use(): void
    {
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->connectShopify($this->tenant);
        $this->actingAs($editor);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Your account owner or an admin does this step.')
            ->assertDontSee('/onboarding/', false);
    }

    public function test_everything_done_says_so(): void
    {
        $this->completeSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('11 of 11 steps done')
            ->assertSee('Everything is in place.')
            ->assertDontSee('data-current="true"', false);
    }

    public function test_staff_never_get_the_setup_page(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(Setup::getUrl())->assertRedirect('/admin/clients');
        $this->assertNotContains('Setup', $this->sidebar($this->get('/admin')->assertOk()));
    }

    public function test_setup_leaves_once_the_app_is_live(): void
    {
        $this->tenant->forceFill(['app_status' => AppStatus::Live->value])->save();
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertForbidden();
        $this->assertNotContains('Setup', $this->sidebar($this->get('/admin')->assertOk()));
    }

    // ---- Overview and staff form ----

    public function test_the_overview_shows_setup_progress_and_the_next_step(): void
    {
        // The Overview opens once the critical steps are done (until then the client is on Setup).
        $this->completeCriticalSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get('/admin')->assertOk()
            ->assertSee('5 of 11 steps done')
            ->assertSee('Next: Payments.')
            ->assertSee('Continue setup')
            ->assertSee(Setup::getUrl());
    }

    public function test_staff_see_the_list_read_only_on_the_client_form(): void
    {
        $this->connectShopify($this->tenant);
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertSee('Connect your store')
            ->assertSee('data-step="shopify" data-state="done"', false)
            ->assertSee('data-step="template" data-state="to_do"', false)
            ->assertSee('data-interactive="false"', false)
            ->assertDontSee('Continue setup');
    }

    // ---- Landing after sign-in ----

    private function signIn(User $user)
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'secret'])
            ->call('authenticate')
            ->assertHasNoFormErrors();
    }

    public function test_a_client_with_setup_to_finish_lands_on_setup(): void
    {
        $this->signIn($this->owner)->assertRedirect(Setup::getUrl());
    }

    public function test_a_client_mid_way_lands_on_setup_not_the_dashboard(): void
    {
        $this->connectShopify($this->tenant);
        $this->chooseTemplate($this->tenant);
        $this->completeOnboarding();

        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);

        $this->signIn($admin)->assertRedirect(Setup::getUrl());
    }

    public function test_a_client_with_critical_setup_done_lands_on_the_portal(): void
    {
        $this->completeCriticalSetup($this->tenant);

        $this->signIn($this->owner)->assertRedirect(Filament::getUrl());
    }

    public function test_staff_never_land_on_setup(): void
    {
        $this->signIn($this->makeStaff())->assertRedirect(Filament::getUrl());
    }
}
