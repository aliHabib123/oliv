<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\WelcomeScreens;
use App\Livewire\WelcomeScreensPreview;
use App\Models\Tenant;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 8.9 item 1: Welcome screens on the shared layout. Compact layout cards in one row, the three slides as
 * collapsible panels in one list that can be reordered by drag or with Move up / Move down (the order is what
 * shoppers swipe through), the phone following the slide being edited and drawn like the app's welcome screens.
 */
class WelcomeSlidesTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Storage::fake('public');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->actingAs($this->makeClient($this->tenant));
    }

    /** Three published slides titled One, Two and Three. */
    private function publishSlides(): void
    {
        $this->tenant->welcome_screens = ['version' => 1, 'enabled' => true, 'preset' => 'carousel', 'screens' => array_map(fn (string $title): array => [
            'image' => ['url' => "https://cdn.example.com/{$title}.jpg", 'ratio' => 'welcome'],
            'title' => ['en' => $title],
            'text' => ['en' => "About {$title}"],
        ], ['One', 'Two', 'Three'])];
        $this->tenant->save();
    }

    /** @return list<string> slide titles in the editor's order */
    private static function titles(Testable $page): array
    {
        return array_map(fn (array $screen): string => $screen['title']['en'], array_values($page->get('data.screens')));
    }

    /** @return list<string> slide titles of the saved draft */
    private function draftTitles(): array
    {
        return array_map(fn (array $screen): string => $screen['title']['en'], $this->tenant->fresh()->welcome_screens_draft['screens']);
    }

    private static function slideAction(string $name, array $arguments): TestAction
    {
        return TestAction::make($name)->schemaComponent('screens', 'form')->arguments($arguments);
    }

    // ---------- Page ----------

    public function test_the_page_loads_for_a_client(): void
    {
        $this->publishSlides();

        $this->get('/admin/welcome-screens')->assertOk()
            ->assertSee(['Slide 1 · One', 'Slide 2 · Two', 'Slide 3 · Three', 'Preview of your draft'])
            ->assertSee('data-yc-editor', false);
    }

    public function test_staff_are_sent_to_clients(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin/welcome-screens')->assertRedirect('/admin/clients');
    }

    public function test_layout_cards_are_compact_in_one_row(): void
    {
        $html = $this->get('/admin/welcome-screens')->assertOk()->getContent();

        $this->assertSame(3, preg_match_all('/class="yc-preset-card( yc-preset-card-on)?"/', $html));
        $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
        $this->assertMatchesRegularExpression('/\.yc-editor-form \.yc-preset-cards \{\s*grid-template-columns: repeat\(3, minmax\(0, 1fr\)\);/', $css);
    }

    public function test_each_layout_card_says_what_it_is_on_hover_and_keyboard_focus(): void
    {
        $html = $this->get('/admin/welcome-screens')->assertOk()->getContent();

        // QA 8.9: a visible popover tied to the card, read once by screen readers; no mouse-only title.
        $this->assertMatchesRegularExpression('/data-preset="carousel"\s+aria-describedby="yc-preset-description-carousel"/', $html);
        $this->assertMatchesRegularExpression('/<span class="yc-preset-card-description" id="yc-preset-description-carousel" role="tooltip">Three slides shoppers swipe through, each with an image and a message.<\/span>/', $html);
        $this->assertDoesNotMatchRegularExpression('/class="yc-preset-card[^"]*"[^>]*\stitle=/', $html);

        $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
        $this->assertMatchesRegularExpression('/&:hover \.yc-preset-card-description,\s*&:focus-visible \.yc-preset-card-description \{\s*opacity: 1;\s*visibility: visible;/', $css);
    }

    public function test_slides_are_collapsible_panels_in_one_reorderable_list(): void
    {
        $this->publishSlides();

        $html = Livewire::test(WelcomeScreens::class)->html();

        $this->assertSame(3, substr_count($html, 'class="fi-fo-repeater-item '));
        preg_match_all('/isCollapsed:\s+(true|false)\s*,\s*\}"[^>]*class="fi-fo-repeater-item /', $html, $open);
        $this->assertSame(['false', 'true', 'true'], $open[1], 'one panel open at a time, the first to start with');
        $this->assertStringContainsString('x-sortable-handle', $html, 'dragged by a handle');
        $this->assertStringContainsString('Move up', $html);
        $this->assertStringContainsString('Move down', $html);
        // Three slides stay three: none added, removed or copied.
        $this->assertStringNotContainsString('Add to slides', $html);
        $this->assertStringNotContainsString('fi-fo-repeater-add', $html);
    }

    // ---------- Reorder ----------

    public function test_dragging_a_slide_changes_the_order_and_the_order_is_saved_and_published(): void
    {
        $this->publishSlides();
        $page = Livewire::test(WelcomeScreens::class);
        [$one, $two, $three] = array_keys($page->get('data.screens'));

        // Three dragged to the top.
        $page->callAction(self::slideAction('reorder', ['items' => [$three, $one, $two]]))
            ->assertSet('data.screens', fn (array $screens): bool => array_keys($screens) === [$three, $one, $two])
            ->assertSet('previewWelcome', fn (array $welcome): bool => array_column(array_column($welcome['screens'], 'title'), 'en') === ['Three', 'One', 'Two'])
            // The phone shows the slide that moved, at its new place.
            ->assertDispatched(WelcomeScreensPreview::SLIDE_EVENT, slide: 0)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['Three', 'One', 'Two'], $this->draftTitles());

        $page->call('publish')->assertHasNoErrors();
        $this->assertSame(['Three', 'One', 'Two'], array_map(fn (array $screen) => $screen['title']['en'], $this->tenant->fresh()->welcome_screens['screens']));

        // Reopened in the saved order.
        $this->assertSame(['Three', 'One', 'Two'], self::titles(Livewire::test(WelcomeScreens::class)));
    }

    public function test_move_up_and_move_down_change_the_order_from_the_keyboard(): void
    {
        $this->publishSlides();
        $page = Livewire::test(WelcomeScreens::class);
        [$one, $two, $three] = array_keys($page->get('data.screens'));

        $page->callAction(self::slideAction('moveUp', ['item' => $two]))
            ->assertDispatched(WelcomeScreensPreview::SLIDE_EVENT, slide: 0);
        $this->assertSame(['Two', 'One', 'Three'], self::titles($page));

        $page->callAction(self::slideAction('moveDown', ['item' => $one]))
            ->assertDispatched(WelcomeScreensPreview::SLIDE_EVENT, slide: 2);
        $this->assertSame(['Two', 'Three', 'One'], self::titles($page));

        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['Two', 'Three', 'One'], $this->draftTitles());
    }

    public function test_after_a_move_each_panel_tells_the_phone_its_new_place(): void
    {
        $this->publishSlides();
        $page = Livewire::test(WelcomeScreens::class);
        [, , $three] = array_keys($page->get('data.screens'));

        // A full render (the move itself redraws only the list in the browser).
        $page->callAction(self::slideAction('moveUp', ['item' => $three]))->call('$refresh');

        // The panels read Slide 1 · One, Slide 2 · Three, Slide 3 · Two, and each carries its new place.
        $html = $page->html();
        $this->assertMatchesRegularExpression('/Slide 1 · One.*Slide 2 · Three.*Slide 3 · Two/s', $html);
        $this->assertSame(['0', '1', '2'], $this->slideMarkers($html));
        $this->assertStringContainsString("window.Livewire.dispatch('welcome-slide-focused', { slide: Number(marker.dataset.welcomeSlide) })", html_entity_decode($html, ENT_QUOTES));
    }

    /** @return list<string> */
    private function slideMarkers(string $html): array
    {
        preg_match_all('/data-welcome-slide="(\d)"/', $html, $matches);

        return $matches[1];
    }

    public function test_a_switch_to_three_slides_gives_a_reorderable_list(): void
    {
        $page = Livewire::test(WelcomeScreens::class)->call('choosePreset', 'carousel');
        $keys = array_keys($page->get('data.screens'));

        $this->assertCount(3, $keys);
        $this->assertNotContains(0, $keys, 'items are keyed, so a move keeps each slide’s fields');

        $page->callAction(self::slideAction('reorder', ['items' => [$keys[2], $keys[0], $keys[1]]]))
            ->assertSet('data.screens', fn (array $screens): bool => array_keys($screens) === [$keys[2], $keys[0], $keys[1]]);
    }

    // ---------- Phone ----------

    public function test_the_phone_follows_the_slide_being_edited(): void
    {
        $this->publishSlides();
        $welcome = $this->tenant->fresh()->welcome_screens;

        Livewire::test(WelcomeScreensPreview::class, ['welcome' => $welcome])
            ->assertSee('data-slide="1"', false)
            ->dispatch(WelcomeScreensPreview::SLIDE_EVENT, slide: 1)
            ->assertSee('data-slide="2"', false)
            ->assertSee('Two');
    }

    public function test_the_phone_draws_the_apps_welcome_screens(): void
    {
        $this->publishSlides();
        $welcome = $this->tenant->fresh()->welcome_screens;

        $preview = Livewire::test(WelcomeScreensPreview::class, ['welcome' => $welcome]);
        $html = $preview->html();
        // Picture under the status bar, centred copy, pill dots (one on), Skip, and the Theme's button.
        $this->assertStringContainsString('yc-welcome-image', $html);
        $this->assertStringContainsString('yc-welcome-title', $html);
        $this->assertSame(1, substr_count($html, 'yc-welcome-dot yc-welcome-dot-on'));
        $this->assertSame(3, preg_match_all('/class="yc-welcome-dot( yc-welcome-dot-on)?"/', $html));
        $this->assertMatchesRegularExpression('/class="yc-welcome-skip"[^>]*>\s*Skip/', $html);
        $this->assertMatchesRegularExpression('/class="yc-welcome-button"[^>]*>\s*Next/', $html);

        // Last slide: Skip keeps its place unseen and the button says Get started, as in the app.
        $html = $preview->call('showSlide', 2)->html();
        $this->assertMatchesRegularExpression('/class="yc-welcome-skip yc-welcome-skip-hidden"[^>]*aria-hidden="true"/', $html);
        $this->assertMatchesRegularExpression('/class="yc-welcome-button"[^>]*>\s*Get started/', $html);

        $css = (string) file_get_contents(public_path('css/phone-frame.css'));
        // No top safe area: the status bar floats over the picture; the button is 48 pt high.
        $this->assertMatchesRegularExpression('/\.yc-welcome \{[^}]*& > \.yc-phone-status \{\s*position: absolute;/s', $css);
        $this->assertMatchesRegularExpression('/\.yc-welcome-button \{[^}]*height: 48px;/s', $css);
        $this->assertMatchesRegularExpression('/\.yc-welcome-slides > \.yc-welcome-image \{\s*max-height: 68%;/', $css);
    }
}
