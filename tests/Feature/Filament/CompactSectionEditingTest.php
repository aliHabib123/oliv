<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Filament\Schemas\HomeSectionBlocks;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\LandingPages\LandingPagePublisher;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 8.17: compact section editing (Home, landing pages). The schedule is one line ("Shown: always · Change")
 * that opens two small fields, saved and published exactly as before; shown or hidden is the row's eye only;
 * lists inside a section are compact rows (title, Move up / Move down, delete, open).
 */
class CompactSectionEditingTest extends TestCase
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
            'home_layout_mode' => HomeLayoutMode::Single,
        ]);
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_storefront_token' => 'token'])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private static function bar(string $id, array $messages, ?array $schedule = null, bool $visible = true): array
    {
        return array_filter([
            'id' => $id, 'type' => 'announcement_bar', 'version' => 1, 'visible' => $visible, 'schedule' => $schedule,
            'props' => ['messages' => array_map(fn (string $text): array => ['text' => ['en' => $text]], $messages)],
        ], fn ($value) => $value !== null);
    }

    private static function hero(string $id, array $titles): array
    {
        return ['id' => $id, 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => array_map(fn (string $title): array => [
            'image' => ['url' => 'https://cdn.example.com/hero.jpg', 'ratio' => 'hero'],
            'title' => ['en' => $title],
            'link' => ['type' => 'collection', 'value' => 'fake-collection-women'],
        ], $titles)]];
    }

    private function home(array $sections): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Home',
            'status' => 'active',
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
            'published_at' => now(),
        ]);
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

    /** The field of the page's form at this state path. */
    private static function field(Testable $page, string $statePath): mixed
    {
        return collect($page->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field) => $field->getStatePath() === $statePath);
    }

    /** @return list<string|null> the served Home's section ids */
    private function servedIds(): array
    {
        return array_column($this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('sections'), 'id');
    }

    // ---------- Pages load ----------

    public function test_home_screen_and_landing_page_load_for_a_client_and_staff_is_sent_away(): void
    {
        $this->home([self::bar('sec_bar', ['Free delivery'])]);
        $page = app(LandingPagePublisher::class)->create($this->tenant, 'winter-sale', [
            'title' => ['en' => 'Winter sale'], 'banner' => null, 'sections' => [['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'], 'title' => ['en' => 'Coats'],
            ]]],
            'product_scope' => ['categories' => ['fake-collection-women'], 'brands' => []], 'starts_at' => null, 'ends_at' => null,
        ]);

        $this->actingAs($this->makeClient($this->tenant));
        $this->get(HomeScreen::getUrl())->assertOk()->assertSee(['Shown: always', 'Change', 'Times in Dubai (GMT+4).'], false)
            ->assertDontSee(['Show on the home screen', 'Save and publish as usual']);
        $this->get(EditLandingPage::getUrl(['record' => $page]))->assertOk()->assertSee('Shown: always')
            ->assertDontSee(['Show on this page', 'Save and publish as usual']);

        $this->actingAs($this->makeStaff());
        $this->get(HomeScreen::getUrl())->assertRedirect();
    }

    // ---------- 1. Schedule ----------

    public function test_the_schedule_is_one_line_that_opens_two_small_fields(): void
    {
        $this->home([
            self::bar('sec_always', ['Always']),
            self::bar('sec_range', ['Range'], ['starts_at' => '2027-01-12T05:00:00Z', 'ends_at' => '2027-01-20T14:00:00Z']),
            self::bar('sec_from', ['From'], ['starts_at' => '2026-12-20T05:00:00Z', 'ends_at' => null]),
            self::bar('sec_until', ['Until'], ['starts_at' => null, 'ends_at' => '2026-12-31T20:00:00Z']),
        ]);

        $html = $this->editor()->html();

        // In the client's zone (Dubai, GMT+4); the year only when it isn't this year.
        $this->assertSame(1, substr_count($html, 'Shown: always'));
        $this->assertStringContainsString('Shown: 12 Jan 2027, 09:00 – 20 Jan 2027, 18:00', $html);
        $this->assertStringContainsString('Shown: from 20 Dec, 09:00', $html);
        $this->assertStringContainsString('Shown: until 1 Jan 2027, 00:00', $html);

        // Change opens the fields in place (closed until then); Show always only when there is a schedule.
        $this->assertSame(4, substr_count($html, 'data-yc-schedule-change'));
        $this->assertSame(3, substr_count($html, 'data-yc-schedule-clear'));
        $this->assertSame(4, substr_count($html, 'data-yc-schedule-fields'));
        $this->assertStringContainsString('x-data="{ open: false }"', $html);
        $this->assertStringContainsString('Times in Dubai (GMT+4).', $html);

        // No boxed fieldset and no long paragraph.
        $this->assertStringNotContainsString('fi-fieldset', $html);
        $this->assertStringNotContainsString('Save and publish as usual', $html);
        $this->assertStringNotContainsString('Show from', $html);

        $css = file_get_contents(resource_path('css/filament/admin/theme.css'));
        $this->assertMatchesRegularExpression('/\.yc-schedule \.yc-schedule-fields \{\s*display: none;/', $css);
        $this->assertStringContainsString('.yc-schedule.yc-schedule-open .yc-schedule-fields', $css);
        $this->assertStringContainsString('.yc-schedule .yc-schedule-fields:has(.fi-fo-field-wrp-error-message)', $css, 'A field with an error stays visible.');
    }

    public function test_show_always_clears_both_times_of_this_section(): void
    {
        $this->home([self::bar('sec_bar', ['Sale'], ['starts_at' => '2026-12-20T05:00:00Z', 'ends_at' => null])]);
        $page = $this->editor();
        $key = $this->key($page, 'sec_bar');

        $page->assertSeeHtml("\$wire.set('data.sections.{$key}.data.schedule.starts_at', null, false); \$wire.set('data.sections.{$key}.data.schedule.ends_at', null)");

        // What the button does, then publish: no schedule at all, as before.
        $page->set("data.sections.{$key}.data.schedule.starts_at", null)
            ->set("data.sections.{$key}.data.schedule.ends_at", null)
            ->assertSee('Shown: always')
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertArrayNotHasKey('schedule', HomeTab::where('tenant_id', $this->tenant->id)->sole()->sections[0]);
        $this->assertSame(['sec_bar'], $this->servedIds());
    }

    public function test_a_schedule_is_saved_and_published_exactly_as_before(): void
    {
        $this->home([self::bar('sec_kept', ['Kept'], ['starts_at' => '2026-12-01T18:00:00Z', 'ends_at' => '2026-12-31T20:00:00Z']), self::hero('sec_new', ['New'])]);
        $page = $this->editor();
        $new = $this->key($page, 'sec_new');

        // Untouched: saving makes no draft.
        $page->call('save')->assertHasNoErrors();
        $tab = HomeTab::where('tenant_id', $this->tenant->id)->sole();
        $this->assertNull($tab->draft_sections);

        // Typed in the client's zone, saved as a draft in UTC, served only once published and in its window.
        $page->set("data.sections.{$new}.data.schedule.starts_at", '2026-12-20 09:00:00')
            ->assertSee('Shown: from 20 Dec, 09:00')
            ->call('save')
            ->assertHasNoErrors();

        $tab->refresh();
        $this->assertSame(['starts_at' => '2026-12-20T05:00:00Z', 'ends_at' => null], $tab->draft_sections[1]['schedule']);
        $this->assertSame(['starts_at' => '2026-12-01T18:00:00Z', 'ends_at' => '2026-12-31T20:00:00Z'], $tab->draft_sections[0]['schedule']);
        $this->assertSame(['sec_kept', 'sec_new'], $this->servedIds());

        $page->call('publish')->assertHasNoErrors();

        $tab->refresh();
        $this->assertSame(['starts_at' => '2026-12-20T05:00:00Z', 'ends_at' => null], $tab->sections[1]['schedule']);
        $this->assertSame(['starts_at' => '2026-12-01T18:00:00Z', 'ends_at' => '2026-12-31T20:00:00Z'], $tab->sections[0]['schedule']);
        $this->assertSame(['sec_kept'], $this->servedIds());

        Carbon::setTestNow('2026-12-20 05:00:00');
        $this->assertSame(['sec_kept', 'sec_new'], $this->servedIds());
    }

    public function test_the_end_must_still_be_after_the_start(): void
    {
        $this->home([self::bar('sec_bar', ['Sale'])]);
        $page = $this->editor();
        $key = $this->key($page, 'sec_bar');

        $page->set("data.sections.{$key}.data.schedule.starts_at", '2026-12-20 09:00:00')
            ->set("data.sections.{$key}.data.schedule.ends_at", '2026-12-19 09:00:00')
            ->call('save')
            ->assertHasErrors(["data.sections.{$key}.data.schedule.ends_at"])
            ->assertSee('The end must be after the start.');
    }

    // ---------- 2. Visibility ----------

    public function test_visibility_is_set_by_the_rows_eye_only(): void
    {
        $tab = $this->home([self::bar('sec_bar', ['Sale']), self::hero('sec_hero', ['Coats'])]);
        $page = $this->editor();
        $bar = $this->key($page, 'sec_bar');

        // No toggle inside the section: the value rides along in a hidden field.
        $this->assertInstanceOf(Hidden::class, self::field($page, "data.sections.{$bar}.data.visible"));
        $this->assertFalse(collect($page->instance()->form->getFlatFields(withHidden: true))->contains(fn ($field) => $field instanceof Toggle && str_ends_with($field->getStatePath(), '.visible')));
        $page->assertDontSee(['Show on the home screen', 'Turn off to hide this section']);

        $page->callAction(TestAction::make('toggleVisible')->schemaComponent('sections', 'form')->arguments(['item' => $bar]))
            ->assertSet("data.sections.{$bar}.data.visible", false)
            ->assertSeeHtml('yc-section-row-hidden')
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertSame([false, true], array_column($tab->fresh()->sections, 'visible'));
        $this->assertSame(['sec_hero'], $this->servedIds());

        // Reopened and saved without touching it: still hidden.
        $page = Livewire::test(HomeScreen::class);
        $bar = $this->key($page, 'sec_bar');
        $page->assertSet("data.sections.{$bar}.data.visible", false)
            ->call('publish')
            ->assertHasNoErrors();
        $this->assertSame([false, true], array_column($tab->fresh()->sections, 'visible'));

        // The eye shows it again.
        $page->callAction(TestAction::make('toggleVisible')->schemaComponent('sections', 'form')->arguments(['item' => $bar]))
            ->call('publish')
            ->assertHasNoErrors();
        $this->assertSame(['sec_bar', 'sec_hero'], $this->servedIds());
    }

    // ---------- 3. Lists inside a section ----------

    public function test_lists_inside_a_section_are_compact_rows(): void
    {
        $this->home([self::bar('sec_bar', ['Free delivery', 'New season']), self::hero('sec_hero', ['Coats', ''])]);
        $page = $this->editor();
        $bar = $this->key($page, 'sec_bar');
        $hero = $this->key($page, 'sec_hero');

        foreach (["data.sections.{$bar}.data.props.messages", "data.sections.{$hero}.data.props.slides"] as $path) {
            $list = self::field($page, $path);
            $this->assertInstanceOf(Repeater::class, $list);
            $this->assertTrue($list->isCollapsible());
            $this->assertTrue($list->isReorderableWithButtons(), 'Move up / Move down for the keyboard.');
            $this->assertTrue($list->isReorderableWithDragAndDrop());
            $this->assertFalse($list->isCloneable());
            $this->assertContains('yc-item-list', explode(' ', $list->getExtraAttributes()['class'] ?? ''));

            // Every row starts closed.
            foreach (array_keys($page->get($path)) as $item) {
                $this->assertTrue($list->isCollapsed($list->getChildSchema($item)));
            }
        }

        // Rows show the title, else the kind and place.
        $slides = self::field($page, "data.sections.{$hero}.data.props.slides");
        [$first, $second] = array_keys($page->get("data.sections.{$hero}.data.props.slides"));
        // Card 9.4: labels are HTML (a dot marks text missing in the language being edited).
        $this->assertSame('Coats', (string) $slides->getItemLabel($first));
        $this->assertSame('Slide 2', (string) $slides->getItemLabel($second));
        $this->assertSame('Free delivery', (string) self::field($page, "data.sections.{$bar}.data.props.messages")->getItemLabel(array_key_first($page->get("data.sections.{$bar}.data.props.messages"))));

        $html = $page->html();
        $this->assertStringNotContainsString('Collapse all', $html);
        $this->assertStringNotContainsString('Expand all', $html);

        // One open at a time and a new item opens: editor-layout.js treats repeater items like section rows.
        $js = file_get_contents(public_path('js/editor-layout.js'));
        $this->assertStringContainsString(".fi-fo-repeater-item'", $js);
    }

    public function test_the_first_empty_item_starts_open_and_the_others_closed(): void
    {
        $this->home([['id' => 'sec_bar', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true, 'props' => ['messages' => [
            ['text' => ['en' => 'Filled']], [], [],
        ]]]]);
        $page = $this->editor();
        $path = "data.sections.{$this->key($page, 'sec_bar')}.data.props.messages";
        $list = self::field($page, $path);

        $this->assertSame([true, false, true], array_map(
            fn (string $item): bool => $list->isCollapsed($list->getChildSchema($item)),
            array_keys($page->get($path)),
        ));
    }

    public function test_a_new_two_banners_section_opens_banner_1(): void
    {
        $this->home([self::hero('sec_hero', ['Coats'])]);
        $page = $this->editor()->call('addSection', 'banner_pair');

        $key = array_key_last($page->get('data.sections'));
        $this->assertSame('banner_pair', $page->get("data.sections.{$key}.type"));
        $path = "data.sections.{$key}.data.props.items";
        $this->assertCount(2, $page->get($path));

        // Each row's starting state, as drawn: Banner 1 open, Banner 2 closed.
        preg_match_all('/isCollapsed:\s+(true|false)\s*,(?:(?!isCollapsed:).)*?(Banner \d)\s/s', $page->html(), $rows, PREG_SET_ORDER);
        $this->assertSame(['Banner 1' => 'false', 'Banner 2' => 'true'], array_column($rows, 1, 2));
    }

    public function test_move_up_and_down_reorder_a_sections_messages_and_the_order_is_published(): void
    {
        $tab = $this->home([self::bar('sec_bar', ['One', 'Two', 'Three'])]);
        $page = $this->editor();
        $bar = $this->key($page, 'sec_bar');
        $path = "data.sections.{$bar}.data.props.messages";
        $list = self::field($page, $path);
        [$one, $two, $three] = array_keys($page->get($path));
        $action = fn (string $name, string $item): TestAction => TestAction::make($name)->schemaComponent(Str::after($list->getKey(), 'form.'), 'form')->arguments(['item' => $item]);

        $page->callAction($action('moveDown', $one));
        $this->assertSame([$two, $one, $three], array_keys($page->get($path)));

        $page->callAction($action('moveUp', $three));
        $this->assertSame([$two, $three, $one], array_keys($page->get($path)));

        $page->call('publish')->assertHasNoErrors();

        $this->assertSame(['Two', 'Three', 'One'], array_map(fn (array $message): string => $message['text']['en'], $tab->fresh()->sections[0]['props']['messages']));
        $this->assertSame(['Two', 'Three', 'One'], array_map(fn (array $message): string => $message['text']['en'], $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->json('sections.0.props.messages')));
    }

    public function test_drag_reorders_a_heros_slides(): void
    {
        $tab = $this->home([self::hero('sec_hero', ['A', 'B', 'C'])]);
        $page = $this->editor();
        $hero = $this->key($page, 'sec_hero');
        $path = "data.sections.{$hero}.data.props.slides";
        $list = self::field($page, $path);
        [$a, $b, $c] = array_keys($page->get($path));

        $page->callAction(TestAction::make('reorder')->schemaComponent(Str::after($list->getKey(), 'form.'), 'form')->arguments(['items' => [$c, $a, $b]]))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['C', 'A', 'B'], array_map(fn (array $slide): string => $slide['title']['en'], $tab->fresh()->draft_sections[0]['props']['slides']));
    }

    /**
     * QA 8.17: Filament's builder header stops the click (x-on:click.stop), so a bubbling listener never ran and
     * the phone kept the outline of a field focused before. The row's open click is handled in the capture
     * listener (after Alpine toggles) and the opened section stays the hover fallback. Checked in Chrome
     * against the real page (card-notes/8.17.md); the script has no JS test runner.
     */
    public function test_opening_a_sections_row_moves_the_phone_outline_to_it(): void
    {
        $js = file_get_contents(public_path('js/editor-layout.js'));

        $this->assertStringNotContainsString("closest('[data-yc-editor] .yc-editor-form .fi-fo-builder-item-header')", $js, 'No bubbling header listener left.');

        // The capture listener (…, true) opens one group at a time and outlines the opened row.
        $this->assertMatchesRegularExpression(
            "/document\\.addEventListener\\('click', function \\(event\\) \\{(?:(?!addEventListener).)*?closest\\('\\.fi-fo-builder-item-header'\\)(?:(?!addEventListener).)*?closeSiblings\\(item\\)(?:(?!addEventListener).)*?lastOpened = partOf\\(row\\);\\s*highlight\\(lastOpened\\);(?:(?!addEventListener).)*?\\}, true\\);/s",
            $js,
        );
        $this->assertStringContainsString('highlight(key || focusedPart() || lastOpened);', $js);
        $this->assertStringContainsString("lastOpened = key;\n        highlight(key);", $js, 'A click on the phone opens and remembers its section too.');

        // The page marks each section's fields with its key, which partOf() finds from the row.
        $this->home([self::bar('sec_bar', ['Sale']), self::hero('sec_hero', ['Coats'])]);
        $html = $this->editor()->html();
        $this->assertStringContainsString('data-yc-part="section-sec_bar"', $html);
        $this->assertStringContainsString('data-yc-part="section-sec_hero"', $html);
    }

    public function test_section_fields_use_the_compact_size(): void
    {
        $css = file_get_contents(resource_path('css/filament/admin/theme.css'));

        $this->assertMatchesRegularExpression('/\.yc-editor-form \.fi-fo-builder-item-content \{.*?\.fi-fo-field-label-content \{\s*font-size: 0\.75rem;/s', $css);
        $this->assertMatchesRegularExpression('/\.yc-editor-form \.yc-item-list \{.*?\.fi-fo-repeater-item-header \{\s*min-height: 2\.25rem;/s', $css);
        $this->assertSame(120, HomeSectionBlocks::IMAGE_PREVIEW_HEIGHT);
    }
}
