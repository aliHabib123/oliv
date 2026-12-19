<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Widgets\ClientLiveContent;
use App\Livewire\HomeScreenPreview;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Home\HomeTabCache;
use App\Services\Overview\ClientOverview;
use App\Support\ClientTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.4: start and end per Home screen section, edited in the client's time zone and stored
 * in UTC; /v1/home serves only sections live at request time; the preview can show any moment;
 * the Overview lists the schedules in the client's time zone.
 */
class HomeSchedulingTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => []]]])]);
        $this->setUpPortal();
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            // Card 8.8: these tests edit the one Home screen.
            'home_layout_mode' => HomeLayoutMode::Single,
        ]);
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_storefront_token' => 'token'])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private static function promo(string $id, string $title, ?string $startsAt = null, ?string $endsAt = null): array
    {
        $section = ['id' => $id, 'type' => 'promo_banner', 'version' => 1, 'visible' => true];

        if ($startsAt !== null || $endsAt !== null) {
            $section['schedule'] = ['starts_at' => $startsAt, 'ends_at' => $endsAt];
        }

        return $section + ['props' => [
            'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'],
            'title' => ['en' => $title],
        ]];
    }

    private function publishedTab(array $sections): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
            'published_at' => now(),
        ]);
    }

    private function homeIds(): array
    {
        return array_column($this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('sections'), 'id');
    }

    private function editor(): Testable
    {
        $this->actingAs($this->makeClient($this->tenant));

        return Livewire::test(HomeScreen::class);
    }

    private function key(Testable $page, string $sectionId): string
    {
        foreach ($page->get('data.sections') as $key => $item) {
            if (($item['data']['id'] ?? null) === $sectionId) {
                return $key;
            }
        }

        $this->fail("No section {$sectionId} in the editor");
    }

    private function useTimezone(string $timezone): void
    {
        $this->tenant->forceFill(['timezone' => $timezone])->save();
    }

    // ---------- /v1/home ----------

    public function test_home_serves_a_section_from_its_start_until_just_before_its_end(): void
    {
        $this->publishedTab([
            self::promo('always', 'Always'),
            self::promo('window', 'Weekend', '2026-12-10T12:00:10Z', '2026-12-10T12:00:20Z'),
        ]);

        $this->assertSame(['always'], $this->homeIds(), 'One second before the start: not shown.');

        Carbon::setTestNow('2026-12-10 12:00:10');
        $this->assertSame(['always', 'window'], $this->homeIds(), 'At the start: shown.');

        Carbon::setTestNow('2026-12-10 12:00:19');
        $this->assertSame(['always', 'window'], $this->homeIds());

        Carbon::setTestNow('2026-12-10 12:00:20');
        $this->assertSame(['always'], $this->homeIds(), 'At the end: gone.');
    }

    public function test_the_home_cache_never_serves_a_section_before_its_start_or_after_its_end(): void
    {
        $this->publishedTab([
            self::promo('always', 'Always'),
            self::promo('soon', 'Soon', '2026-12-10T12:01:00Z', '2026-12-10T12:02:00Z'),
        ]);

        $this->assertSame(['always'], $this->homeIds());
        $generation = Cache::get('home_tab_generation:'.$this->tenant->id);

        // Prove the next answers come from the cache: a change behind the model's back is not seen.
        DB::table('home_tabs')->where('tenant_id', $this->tenant->id)->update(['sections' => json_encode([self::promo('other', 'Other')])]);
        $this->assertTrue(Cache::has(HomeTabCache::key($this->tenant->id, 'v2')));

        // Well within the cache's lifetime, the cached tab still follows the schedule.
        Carbon::setTestNow('2026-12-10 12:01:00');
        $this->assertSame(['always', 'soon'], $this->homeIds());

        Carbon::setTestNow('2026-12-10 12:02:00');
        $this->assertSame(['always'], $this->homeIds());
        $this->assertSame($generation, Cache::get('home_tab_generation:'.$this->tenant->id));
    }

    public function test_a_schedule_saved_as_a_draft_changes_nothing_until_published(): void
    {
        $this->publishedTab([self::promo('sec_promo', 'Sale')]);
        $page = $this->editor();
        $key = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$key}.data.schedule.starts_at", '2026-12-20 09:00:00')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['sec_promo'], $this->homeIds());
        $this->assertArrayNotHasKey('schedule', HomeTab::where('tenant_id', $this->tenant->id)->sole()->sections[0]);

        $page->call('publish')->assertHasNoErrors();

        $this->assertSame([], $this->homeIds());
        $this->assertSame(['starts_at' => '2026-12-20T05:00:00Z', 'ends_at' => null], HomeTab::where('tenant_id', $this->tenant->id)->sole()->sections[0]['schedule']);
    }

    // ---------- Editor ----------

    public function test_the_editor_shows_stored_times_in_the_clients_time_zone(): void
    {
        $this->publishedTab([self::promo('sec_promo', 'Sale', '2026-12-01T18:00:00Z', '2026-12-31T20:00:00Z')]);

        $page = $this->editor();
        $key = $this->key($page, 'sec_promo');

        // Default time zone: Asia/Dubai (GMT+4).
        $page->assertSet("data.sections.{$key}.data.schedule.starts_at", '2026-12-01 22:00:00')
            ->assertSet("data.sections.{$key}.data.schedule.ends_at", '2027-01-01 00:00:00')
            ->assertSee(['Shown: 1 Dec, 22:00 – 1 Jan 2027, 00:00', 'Times in Dubai (GMT+4).']);

        // Saving without touching them keeps exactly the stored UTC times.
        $page->call('save')->assertHasNoErrors();
        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->sole()->draft_sections, 'Unchanged: no draft.');
    }

    public function test_times_typed_in_a_zone_with_summer_time_are_stored_in_utc(): void
    {
        $this->useTimezone('Europe/London');
        $this->publishedTab([self::promo('sec_promo', 'Sale')]);

        $page = $this->editor();
        $key = $this->key($page, 'sec_promo');

        // 10:00 London is 09:00 UTC in July (BST) and 10:00 UTC in December (GMT).
        $page->set("data.sections.{$key}.data.schedule.starts_at", '2026-07-01 10:00:00')
            ->set("data.sections.{$key}.data.schedule.ends_at", '2026-12-24 10:00:00')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(
            ['starts_at' => '2026-07-01T09:00:00Z', 'ends_at' => '2026-12-24T10:00:00Z'],
            HomeTab::where('tenant_id', $this->tenant->id)->sole()->draft_sections[0]['schedule'],
        );

        // Reopened: shown as typed.
        $page = Livewire::test(HomeScreen::class);
        $key = $this->key($page, 'sec_promo');
        $page->assertSet("data.sections.{$key}.data.schedule.starts_at", '2026-07-01 10:00:00')
            ->assertSet("data.sections.{$key}.data.schedule.ends_at", '2026-12-24 10:00:00');
    }

    public function test_the_end_must_be_after_the_start(): void
    {
        $this->publishedTab([self::promo('sec_promo', 'Sale')]);
        $page = $this->editor();
        $key = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$key}.data.schedule.starts_at", '2026-12-20 09:00:00')
            ->set("data.sections.{$key}.data.schedule.ends_at", '2026-12-19 09:00:00')
            ->call('save')
            ->assertHasErrors(["data.sections.{$key}.data.schedule.ends_at"])
            ->assertSee('The end must be after the start.');

        $page->set("data.sections.{$key}.data.schedule.ends_at", '2026-12-20 09:00:00')
            ->call('publish')
            ->assertHasErrors(["data.sections.{$key}.data.schedule.ends_at"]);

        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->sole()->draft_sections);

        // Only a start, or only an end, is fine.
        $page->set("data.sections.{$key}.data.schedule.ends_at", null)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_clearing_both_times_removes_the_schedule(): void
    {
        $this->publishedTab([self::promo('sec_promo', 'Sale', '2026-12-01T00:00:00Z', '2026-12-31T00:00:00Z')]);
        $page = $this->editor();
        $key = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$key}.data.schedule.starts_at", null)
            ->set("data.sections.{$key}.data.schedule.ends_at", null)
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertArrayNotHasKey('schedule', HomeTab::where('tenant_id', $this->tenant->id)->sole()->sections[0]);
    }

    public function test_the_section_list_marks_scheduled_and_ended_sections(): void
    {
        $this->publishedTab([
            self::promo('sec_live', 'Live now', '2026-12-01T00:00:00Z', '2026-12-31T00:00:00Z'),
            self::promo('sec_soon', 'Gift guide', '2026-12-20T00:00:00Z'),
            self::promo('sec_over', 'Old sale', null, '2026-12-01T00:00:00Z'),
        ]);

        $html = $this->editor()->html();

        $this->assertSame(1, substr_count($html, 'data-schedule="scheduled"'));
        $this->assertSame(1, substr_count($html, 'data-schedule="ended"'));
        // Card 8.8: the badge follows the row's name and summary.
        $this->assertMatchesRegularExpression('/Gift guide<\/span><\/span>\s*<span class="yc-schedule-badge" data-schedule="scheduled">Scheduled<\/span>/', $html);
        $this->assertMatchesRegularExpression('/Old sale<\/span><\/span>\s*<span class="yc-schedule-badge" data-schedule="ended">Ended<\/span>/', $html);
    }

    // ---------- Preview ----------

    public function test_the_preview_follows_the_editors_schedule_in_the_clients_time_zone(): void
    {
        $this->publishedTab([self::promo('sec_promo', 'Sale')]);
        $page = $this->editor();
        $key = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$key}.data.schedule.starts_at", '2026-12-20 09:00:00');

        $this->assertSame(['starts_at' => '2026-12-20T05:00:00Z', 'ends_at' => null], $page->get('previewSections')[0]['schedule']);

        Livewire::test(HomeScreenPreview::class, ['sections' => $page->get('previewSections')])
            ->assertSee('Promo banner · Scheduled: shows from 20 Dec 2026, 09:00')
            ->assertSee('Showing what shoppers see now.');
    }

    public function test_preview_at_shows_what_shoppers_see_at_that_moment(): void
    {
        $sections = [
            self::promo('sec_window', 'Weekend sale', '2026-12-12T05:00:00Z', '2026-12-14T05:00:00Z'),
        ];

        $preview = Livewire::actingAs($this->makeClient($this->tenant))
            ->test(HomeScreenPreview::class, ['sections' => $sections])
            ->assertSee('Scheduled: shows from 12 Dec 2026, 09:00')
            ->assertSeeHtml('yc-app-section-muted');

        // 09:00 Dubai on the 12th is the start: shown, not greyed.
        $preview->set('previewAt', '2026-12-12T09:00')
            ->assertDontSee('Scheduled: shows from')
            ->assertDontSeeHtml('yc-app-section-muted')
            ->assertSee(['Showing what shoppers see on 12 Dec 2026, 09:00.', 'Back to now']);

        $preview->set('previewAt', '2026-12-14T09:00')
            ->assertSee('Schedule ended 14 Dec 2026, 09:00')
            ->assertSeeHtml('yc-app-section-muted');

        // Garbage is ignored (now), and "Back to now" clears it.
        $preview->set('previewAt', 'tomorrow')->assertSee('Showing what shoppers see now.');
        $preview->set('previewAt', '2026-12-13T09:00')->call('previewNow')->assertSet('previewAt', '')->assertSee('Scheduled: shows from');
    }

    public function test_preview_at_reads_the_time_in_the_clients_zone_across_summer_time(): void
    {
        $this->assertSame('2026-07-01T09:00:00Z', HomeScreenPreview::previewMoment('2026-07-01T10:00', 'Europe/London')->format(ClientTime::UTC_FORMAT));
        $this->assertSame('2026-12-01T10:00:00Z', HomeScreenPreview::previewMoment('2026-12-01T10:00', 'Europe/London')->format(ClientTime::UTC_FORMAT));
        $this->assertNull(HomeScreenPreview::previewMoment('', 'Europe/London'));
    }

    // ---------- Overview ----------

    public function test_overview_lists_schedules_with_their_tab_in_the_clients_time_zone(): void
    {
        $this->useTimezone('Europe/London');
        $this->publishedTab([
            self::promo('sec_live', 'Black Friday', '2026-12-01T00:00:00Z', '2026-12-12T18:00:00Z'),
            self::promo('sec_soon', 'Gift guide', '2026-12-13T09:00:00Z'),
        ]);
        HomeTab::create([
            'tenant_id' => $this->tenant->id, 'is_default' => false, 'category_handle' => 'women', 'category_title' => 'Women',
            'name' => 'women', 'status' => 'active', 'sections_source' => HomeTab::SOURCE_V2, 'published_at' => now(),
            'sections' => [self::promo('sec_women', 'Women week', '2026-12-20T00:00:00Z', '2026-12-27T00:00:00Z')],
        ]);

        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(ClientLiveContent::class)
            ->assertSeeInOrder([
                'Live now', 'Black Friday', 'Promo banner · Home', 'Ends 12 Dec, 18:00',
                'Coming up', 'Gift guide', 'Starts 13 Dec, 09:00', 'Women week', 'Promo banner · Women', 'Starts 20 Dec, 00:00',
                'Times in London (GMT+0).',
            ]);

        // The same schedules for a client in Dubai.
        $this->useTimezone('Asia/Dubai');
        Livewire::test(ClientLiveContent::class)
            ->assertSee(['Ends 12 Dec, 22:00', 'Starts 13 Dec, 13:00', 'Times in Dubai (GMT+4).']);
    }

    public function test_overview_lists_are_not_kept_past_a_start_or_end(): void
    {
        $this->publishedTab([
            self::promo('sec_live', 'Ends soon', null, '2026-12-10T12:03:00Z'),
            self::promo('sec_soon', 'Starts soon', '2026-12-10T12:05:00Z', '2026-12-11T00:00:00Z'),
            self::promo('sec_far', 'Far away', '2026-12-24T12:01:00Z'),
        ]);
        $overview = app(ClientOverview::class);

        $content = $overview->liveContent($this->tenant);
        $this->assertSame(['Ends soon'], array_column($content['live'], 'name'));
        $this->assertSame(['Starts soon'], array_column($content['coming_up'], 'name'));
        $this->assertSame('2026-12-10T12:01:00Z', $content['next_change'], '"Far away" enters the 14-day window first.');

        Carbon::setTestNow('2026-12-10 12:01:30');
        $this->assertSame(['Starts soon', 'Far away'], array_column($overview->liveContent($this->tenant)['coming_up'], 'name'));

        Carbon::setTestNow('2026-12-10 12:03:00');
        $this->assertSame([], array_column($overview->liveContent($this->tenant)['live'], 'name'));

        Carbon::setTestNow('2026-12-10 12:05:00');
        $content = $overview->liveContent($this->tenant);
        $this->assertSame(['Starts soon'], array_column($content['live'], 'name'));
        $this->assertSame(['Far away'], array_column($content['coming_up'], 'name'));

        // With nothing about to change, the usual five minutes.
        Carbon::setTestNow('2026-12-11 01:00:00');
        $overview->liveContent($this->tenant);
        Carbon::setTestNow('2026-12-11 01:04:59');
        DB::table('home_tabs')->update(['sections' => json_encode([])]);
        $this->assertSame(['Far away'], array_column($overview->liveContent($this->tenant)['coming_up'], 'name'));
    }

    // ---------- Store details: time zone ----------

    public function test_client_picks_a_time_zone_in_store_details(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $this->get(StoreDetails::getUrl())->assertOk()->assertSee('Time zone');

        Livewire::test(StoreDetails::class)
            ->assertSet('data.timezone', 'Asia/Dubai')
            ->set('data.timezone', 'Europe/London')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Store details saved');

        $this->assertSame('Europe/London', $this->tenant->fresh()->timezone);
        $this->assertArrayNotHasKey('timezone', AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config ?? []);

        Livewire::test(StoreDetails::class)
            ->set('data.timezone', 'Mars/Olympus')
            ->call('save')
            ->assertHasErrors(['data.timezone']);

        $this->assertSame('Europe/London', $this->tenant->fresh()->timezone);
    }

    public function test_home_screen_and_store_details_load_for_clients_and_staff(): void
    {
        $this->publishedTab([self::promo('sec_promo', 'Sale', '2026-12-20T00:00:00Z')]);

        $this->actingAs($this->makeClient($this->tenant));
        $this->get(HomeScreen::getUrl())->assertOk()->assertSee(['Shown: from 20 Dec, 04:00', 'From', 'Until', 'Preview at']);
        $this->get(StoreDetails::getUrl())->assertOk();

        $this->actingAs($this->makeStaff());
        $this->get(HomeScreen::getUrl())->assertRedirect();
        $this->get(StoreDetails::getUrl())->assertRedirect();
    }

    public function test_unknown_or_missing_time_zone_falls_back_to_dubai(): void
    {
        $this->assertSame('Asia/Dubai', (new Tenant)->timezoneName());
        $this->assertSame('Asia/Dubai', (new Tenant(['timezone' => 'Nowhere/City']))->timezoneName());
        $this->assertSame('Asia/Dubai', $this->tenant->fresh()->timezone);
    }

    public function test_client_time_conversions(): void
    {
        $this->assertSame('2026-03-29T00:30:00Z', ClientTime::toUtc('2026-03-29 00:30:00', 'Europe/London'), 'Before the clocks go forward.');
        $this->assertSame('2026-03-29T01:30:00Z', ClientTime::toUtc('2026-03-29 02:30:00', 'Europe/London'), 'After.');
        $this->assertSame('2026-10-25T02:30:00Z', ClientTime::toUtc('2026-10-25 02:30:00', 'Europe/London'), 'After the clocks go back.');
        $this->assertSame('2026-12-01T18:00:00Z', ClientTime::toUtc('2026-12-01T18:00:00Z', 'Asia/Dubai'), 'UTC strings are kept.');
        $this->assertSame('2026-12-01T18:00:00Z', ClientTime::toUtc('2026-12-01T22:00:00+04:00', 'Europe/London'));
        $this->assertNull(ClientTime::toUtc('', 'Asia/Dubai'));
        $this->assertNull(ClientTime::toUtc('not a date', 'Asia/Dubai'));

        $this->assertSame('1 Jul 2026, 10:00', ClientTime::format('2026-07-01T09:00:00Z', 'Europe/London'));
        $this->assertSame('London (GMT+1)', ClientTime::label('Europe/London', Carbon::parse('2026-07-01')));
        $this->assertSame('Kolkata (GMT+5:30)', ClientTime::label('Asia/Kolkata'));
        $this->assertSame('New York (GMT-5)', ClientTime::label('America/New_York'));
    }
}
