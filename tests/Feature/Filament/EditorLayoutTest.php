<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\WelcomeScreens;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Models\HomeTab;
use App\Models\LandingPage;
use App\Models\Preset;
use App\Models\Tenant;
use App\Services\LandingPages\LandingPagePublisher;
use App\Services\Shopify\ShopifyAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\ChoosesTemplate;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 8.5: one editor layout (compact form left, phone fixed right) for every page with a phone
 * preview, and one real phone frame (iPhone 15 class, 393 x 852 points) scaled with a transform.
 */
class EditorLayoutTest extends TestCase
{
    use ChoosesTemplate;
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $tab;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = $this->landingClient('Acme');
        $this->seedConfig($this->tenant);

        $this->tab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => [
                ['id' => 'sec_one', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                    'image' => ['url' => 'https://cdn.example.com/one.jpg', 'ratio' => 'banner'],
                ]],
                ['id' => 'sec_two', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                    'image' => ['url' => 'https://cdn.example.com/two.jpg', 'ratio' => 'banner'],
                ]],
            ],
            'sections_source' => HomeTab::SOURCE_V2,
        ]);

        $welcome = json_decode((string) file_get_contents(base_path('contracts/fixtures/welcome-v1/carousel.json')), true);
        unset($welcome['ok']);
        $this->tenant->forceFill(['welcome_screens' => $welcome])->save();

        $this->page = app(LandingPagePublisher::class)->create($this->tenant, 'winter-sale', [
            'title' => ['en' => 'Winter sale'],
            'banner' => null,
            'sections' => [],
            'product_scope' => ['categories' => [], 'brands' => ['Atelier Noor']],
            'starts_at' => null,
            'ends_at' => null,
        ]);
    }

    private function signIn(): void
    {
        $this->actingAs($this->makeClient($this->tenant));
    }

    // ---------- The phone ----------

    public function test_the_phone_is_a_real_device_with_island_status_bar_and_home_indicator(): void
    {
        $html = Blade::render('<x-phone-frame data-x="1"><p>Hello</p></x-phone-frame>');

        $this->assertStringContainsString('data-phone-size="md"', $html);
        $this->assertStringContainsString('class="yc-phone-box"', $html);
        $this->assertSame(1, substr_count($html, 'class="yc-phone-island"'));
        $this->assertSame(1, substr_count($html, 'class="yc-phone-home"'));
        $this->assertSame(1, substr_count($html, 'class="yc-phone-status"'));
        $this->assertMatchesRegularExpression('/<div class="yc-phone-screen" data-x="1">/', $html, 'attributes land on the screen');
        $this->assertStringContainsString('<p>Hello</p>', $html);

        $small = Blade::render('<x-phone-frame size="sm">Hi</x-phone-frame>');
        $this->assertStringContainsString('yc-phone-wrap yc-phone-wrap-sm', $small);
        $this->assertStringContainsString('class="yc-phone yc-phone-sm"', $small);
    }

    public function test_the_device_is_drawn_at_393_by_852_points_and_scaled_with_a_transform(): void
    {
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));

        $rule = function (string $selector) use ($css): string {
            $this->assertSame(1, preg_match('/\n'.preg_quote($selector, '/').' \{(.*?)\n\}/s', $css, $match), $selector);

            return $match[1];
        };

        // Screen: the iPhone 15 point size, rounded corners, bottom safe area.
        $screen = $rule('.yc-phone-screen');
        $this->assertStringContainsString('width: 393px;', $screen);
        $this->assertStringContainsString('height: 852px;', $screen);
        $this->assertStringContainsString('border-radius: 55px;', $screen);
        $this->assertStringContainsString('padding: 0 0 34px;', $screen);

        // Device: screen plus a 12 point bezel, scaled as a whole.
        $device = $rule('.yc-phone');
        $this->assertStringContainsString('width: 417px;', $device);
        $this->assertStringContainsString('height: 876px;', $device);
        $this->assertStringContainsString('padding: 12px;', $device);
        $this->assertStringContainsString('transform: scale(var(--yc-phone-scale));', $device);

        // The box the page lays out takes the scaled size, so nothing is cut off.
        $box = $rule('.yc-phone-box');
        $this->assertStringContainsString('width: calc(417px * var(--yc-phone-scale));', $box);
        $this->assertStringContainsString('height: calc(876px * var(--yc-phone-scale));', $box);

        $island = $rule('.yc-phone-island');
        $this->assertStringContainsString('width: 126px;', $island);
        $this->assertStringContainsString('height: 37px;', $island);

        $this->assertStringContainsString('height: 54px;', $rule('.yc-phone-status'));
        $this->assertStringContainsString('width: 134px;', $rule('.yc-phone-home'));

        // No zoom left from the old frame: the transform is the only scaling.
        $this->assertDoesNotMatchRegularExpression('/\bzoom:/', $css);

        // In the editor layout the scale comes from the fit script.
        $this->assertStringContainsString('--yc-phone-scale: var(--yc-editor-phone-scale', $rule('.yc-editor-preview .yc-phone-wrap'));
    }

    // ---------- The layout ----------

    public function test_the_layout_puts_the_form_left_and_the_preview_right(): void
    {
        $html = Blade::render('<x-editor-layout label="Your app" data-x="1"><p>Form</p><x-slot:preview><x-phone-frame>Phone</x-phone-frame></x-slot:preview></x-editor-layout>');

        $this->assertStringContainsString('class="yc-editor" data-x="1" data-yc-editor', $html);
        $this->assertStringNotContainsString('data-yc-editor-lift', $html, 'only a page\'s main layout moves up to the title');
        $this->assertMatchesRegularExpression('/class="yc-editor-form" data-yc-accordion>\s*<button type="button" class="yc-editor-toggle" data-yc-editor-open aria-haspopup="dialog">.*?Preview\s*<\/button>\s*<p>Form<\/p>/s', $html);
        $this->assertMatchesRegularExpression('/<aside class="yc-editor-preview" data-yc-editor-preview aria-label="Your app">\s*<div class="yc-editor-preview-inner">\s*<div class="yc-phone-wrap/', $html);
        $this->assertLessThan(strpos($html, 'yc-editor-preview'), strpos($html, 'yc-editor-form'));

        // The sheet's title and Close button (small screens) come after the phone, shown above it with CSS.
        $this->assertGreaterThan(strpos($html, 'class="yc-phone-box"'), strpos($html, 'class="yc-editor-sheet-bar"'));
        $this->assertMatchesRegularExpression('/<span class="yc-editor-sheet-title">Your app<\/span>\s*<button type="button" class="yc-editor-sheet-close" data-yc-editor-close>Close<\/button>/', $html);
        $this->assertNothingBeforeThePhone($html);

        $lifted = Blade::render('<x-editor-layout :lift="true"><x-slot:preview><x-phone-frame>Phone</x-phone-frame></x-slot:preview></x-editor-layout>');
        $this->assertStringContainsString('data-yc-editor data-yc-editor-lift', $lifted);
    }

    public function test_the_layout_css_keeps_the_preview_sticky_beside_a_narrow_form(): void
    {
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));
        $wide = substr($css, strpos($css, '@media (min-width: 1024px)'));
        $small = substr($css, strpos($css, '@media (max-width: 1023.98px)'));

        $this->assertStringContainsString('grid-template-columns: minmax(18rem, 32rem) minmax(20rem, 1fr);', $wide);
        $this->assertMatchesRegularExpression('/\.yc-editor-preview \{\s*position: sticky;\s*top: var\(--yc-editor-top, 1rem\);/', $wide);

        // Level with the page title: the preview column moves up, the title narrows to the form column.
        $this->assertMatchesRegularExpression('/\.yc-editor\[data-yc-editor-lift\] > \.yc-editor-preview \{\s*margin-top: calc\(-1 \* var\(--yc-editor-lift, 0px\)\);/', $wide);
        $this->assertMatchesRegularExpression('/\.fi-page-header-main-ctn:has\(\.yc-editor\[data-yc-editor-lift\]\) > \.fi-header \{\s*max-width: var\(--yc-editor-form-w, 32rem\);/', $wide);

        // Small screens: the preview is a hidden sheet over the page until opened.
        $this->assertMatchesRegularExpression('/\.yc-editor-preview \{\s*position: fixed;\s*inset: 0;/', $small);
        $this->assertMatchesRegularExpression('/\.yc-editor-sheet-open \.yc-editor-preview \{\s*visibility: visible;/', $small);
        $this->assertMatchesRegularExpression('/\.yc-editor-sheet-bar \{\s*display: flex;\s*order: -1;/', $small);

        // The bar's Preview button only shows on small screens.
        $theme = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
        $this->assertMatchesRegularExpression('/@media \(min-width: 1024px\) \{\s*\.fi-btn\.yc-editor-preview-action \{\s*display: none;/', $theme);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function editorPages(): array
    {
        // Page, and a piece of the form that must come after the Save / Publish bar.
        return [
            'Home screen' => ['/admin/home-screen', 'fi-fo-builder'],
            'Welcome screens' => ['/admin/welcome-screens', 'data-welcome-slide'],
            'Landing page edit' => ['/admin/landing-pages/{page}/edit', 'id="form.handle"'],
        ];
    }

    #[DataProvider('editorPages')]
    public function test_editor_pages_use_the_shared_layout_with_the_save_bar_on_top(string $url, string $formPart): void
    {
        $this->signIn();

        $html = $this->get(str_replace('{page}', (string) $this->page->id, $url))->assertOk()->getContent();

        $this->assertSharedLayout($html);
        $this->assertStringContainsString('data-yc-editor data-yc-editor-lift', $html, 'the phone starts level with the page title');

        $bar = strpos($html, 'yc-editor-bar');
        $preview = strpos($html, 'yc-editor-preview-action');
        $this->assertNotFalse($preview, 'Preview button for small screens');
        $this->assertGreaterThan($bar, $preview, 'in the Save bar');
        $this->assertNotFalse($bar, 'Save / Publish bar');
        $this->assertLessThan(strpos($html, $formPart), $bar, 'the bar sits at the top of the form');
        $this->assertGreaterThan(strpos($html, 'yc-editor-form'), $bar, 'the bar is in the form column');
        $this->assertLessThan(strpos($html, 'yc-editor-preview'), $bar);
    }

    public function test_in_app_messages_use_the_shared_layout(): void
    {
        $this->signIn();

        $this->assertSharedLayout($this->get('/admin/notifications')->assertOk()->getContent());
    }

    public function test_sign_up_steps_and_store_categories_use_the_shared_layout(): void
    {
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn([
            ['id' => 'c1', 'title' => 'Shoes', 'handle' => 'shoes', 'image_url' => null],
        ]));

        $shop = Tenant::create(['name' => 'Shop', 'status' => 'active', 'shopify_shop_domain' => 'mystore.myshopify.com', 'shopify_admin_token' => 'shpat_x']);
        $this->seedConfig($shop);

        foreach ([BrandingController::signedShowUrl($shop), CategoriesController::signedShowUrl($shop), StoreInfoController::signedShowUrl($shop)] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            $this->assertSharedLayout($html);
            $this->assertStringContainsString('js/editor-layout.js', $html);
        }

        $this->signIn();
        $html = $this->get('/admin/store-details')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="yc-editor[^"]*"[^>]*data-store-categories|data-store-categories[^>]*class="yc-editor[^"]*"/', $html);
    }

    public function test_the_portal_loads_the_layout_script(): void
    {
        $this->signIn();

        $this->get('/admin')->assertSee('js/editor-layout.js', false)->assertSee('css/phone-frame.css', false);
    }

    /** No page lays out its own preview column, sticky offset or frame: they all go through EditorLayout. */
    public function test_no_page_keeps_its_own_preview_layout(): void
    {
        $previewPages = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Filament'))) as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/LivewireComponent::make\(\w+Preview::class\)/', $code)) {
                $previewPages[] = $file->getFilename();
                $this->assertStringContainsString('EditorLayout::make(', $code, $file->getFilename().' must use the shared editor layout');
            }

            $this->assertStringNotContainsString('position: sticky', $code, $file->getFilename());
        }

        sort($previewPages);
        $this->assertSame(['EditLandingPage.php', 'HomeScreen.php', 'Notifications.php', 'WelcomeScreens.php'], $previewPages);

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path())) as $file) {
            if ($file->isFile()) {
                $this->assertDoesNotMatchRegularExpression('/yc-wizard-layout|yc-home-preview|tb-layout|tb-preview/', (string) file_get_contents($file->getPathname()), $file->getPathname());
            }
        }

        // Views: a live preview component sits only in the shared layout's preview slot, and no view makes
        // its own sticky column.
        foreach (['views/filament', 'views/onboarding', 'views/livewire', 'views/components'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path($dir))) as $file) {
                if (! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                $view = (string) file_get_contents($file->getPathname());

                // Only views that show a preview are barred from their own sticky column; a sticky table
                // header elsewhere is fine.
                if (preg_match('/<livewire:[\w.-]*-preview\b|@livewire\([^)]*Preview|<x-phone-frame\b/', $view)) {
                    $this->assertDoesNotMatchRegularExpression('/position:\s*sticky|\bsticky\b/', $view, $file->getPathname());
                }

                $outsideSlots = preg_replace('/<x-slot:preview>.*?<\/x-slot:preview>/s', '', $view);
                $this->assertDoesNotMatchRegularExpression('/<livewire:[\w.-]*-preview\b/', $outsideSlots, $file->getPathname().' has a preview outside the editor layout');
            }
        }
    }

    public function test_the_staff_preset_editor_uses_the_shared_layout_with_linked_keys(): void
    {
        $this->actingAs($this->makeStaff());
        $preset = Preset::create(['name' => 'Spring', 'theme_id' => $this->tenant->theme_id, 'is_active' => true, 'layout_json' => json_encode([
            ['type' => 'banner', 'data' => ['title' => 'SALE']],
        ])]);

        $html = $this->get('/admin/preset-editor?preset='.$preset->id)->assertOk()->getContent();

        $this->assertSharedLayout($html);
        $this->assertMatchesRegularExpression('/data-yc-editor\s+data-yc-editor-lift/', $html);
        $this->assertStringContainsString('data-yc-part-items="section-"', $html, 'builder items are keyed');
        $this->assertStringContainsString(':data-yc-part="\'section-\' + block.key"', $html, 'phone parts use the same keys');
        $this->assertStringNotContainsString('<style>', substr($html, strpos($html, 'class="yc-editor"'), 200));
    }

    // ---------- Compact form: one group open at a time ----------

    public function test_long_lists_start_with_only_the_first_group_open(): void
    {
        $this->signIn();

        // Home (card 8.8): every section is a compact row; a row opens its fields in place.
        $html = Livewire::test(HomeScreen::class)->html();
        preg_match_all('/isCollapsed:\s+(true|false)\s*,\s*\}"[^>]*class="fi-fo-builder-item /', $html, $home);
        $this->assertSame(['true', 'true'], $home[1]);

        // Welcome screens: the slides are one list (card 8.9), slide 1 open, slides 2 and 3 closed.
        preg_match_all('/isCollapsed:\s+(true|false)\s*,\s*\}"[^>]*class="fi-fo-repeater-item /', Livewire::test(WelcomeScreens::class)->html(), $slides);
        $this->assertSame(['false', 'true', 'true'], $slides[1]);

        // Landing page (card 8.9): the page settings panel and the section rows always show; Banner and Products closed.
        $this->assertSame(
            ['Page settings' => 'false', 'Banner' => 'true', 'Sections' => 'false', 'Products' => 'true'],
            $this->sectionStates(Livewire::test(EditLandingPage::class, ['record' => $this->page->id])->html()),
        );
    }

    /**
     * Collapsible sections in the page, heading => whether it starts closed.
     *
     * @return array<string, string>
     */
    private function sectionStates(string $html): array
    {
        preg_match_all('/<section\s+x-data="\{\s*isCollapsed:\s+(true|false)\s*,.*?fi-section-header-heading[^>]*>\s*([^<]+?)\s*</s', $html, $matches, PREG_SET_ORDER);

        return array_column(array_map(fn (array $m): array => [$m[2], $m[1]], $matches), 1, 0);
    }

    // ---------- Linked editing: form groups and phone parts share data-yc-part ----------

    public function test_form_groups_and_phone_parts_share_their_keys(): void
    {
        $this->signIn();

        $home = $this->get('/admin/home-screen')->assertOk()->getContent();
        $this->assertSame(['section-sec_one', 'section-sec_two'], $this->parts($home, 'form'));
        $this->assertSame(['section-sec_one', 'section-sec_two'], $this->parts($home, 'phone'));

        $welcome = $this->get('/admin/welcome-screens')->assertOk()->getContent();
        $this->assertSame(['slide-0', 'slide-1', 'slide-2'], $this->parts($welcome, 'form'));
        $this->assertSame(['slide-0'], $this->parts($welcome, 'phone'), 'the slide being shown');

        $landing = $this->get("/admin/landing-pages/{$this->page->id}/edit")->assertOk()->getContent();
        $this->assertSame(['page', 'banner', 'products'], $this->parts($landing, 'form'));
        $this->assertSame(['page', 'products'], $this->parts($landing, 'phone'), 'no banner on this page yet');

        $messages = $this->get('/admin/notifications')->assertOk()->getContent();
        $this->assertSame(['message'], $this->parts($messages, 'form'));
        $this->assertSame(['message'], $this->parts($messages, 'phone'));
    }

    public function test_a_new_section_gets_its_key_on_both_sides(): void
    {
        $this->signIn();

        $page = Livewire::test(HomeScreen::class);
        $first = array_keys($page->get('data.sections'))[0];
        $page->set("data.sections.{$first}.data.id", 'sec_new');

        $this->assertStringContainsString('data-yc-part="section-sec_new"', $page->html());
    }

    public function test_the_script_wires_linked_editing_and_the_sheet(): void
    {
        $js = (string) file_get_contents(public_path('js/editor-layout.js'));

        foreach ([
            "addEventListener('focusin'",          // focusing a field outlines its part of the phone
            '[data-yc-editor-preview] [data-yc-part~="', // card 8.6: a part may carry several keys
            'openPart(part.getAttribute(\'data-yc-part\'))', // clicking a part opens its fields
            'scrollIntoView',
            "event.key === 'Escape'",              // the sheet closes with Esc,
            '[data-yc-editor-close]',              // its Close button
            'target === col',                      // or the backdrop,
            'opener.focus()',                      // and focus goes back to the button
            "col.setAttribute('role', 'dialog')",
            '--yc-editor-lift',
        ] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
    }

    /**
     * The data-yc-part keys on one side of the layout, in page order.
     *
     * @return list<string>
     */
    private function parts(string $html, string $side): array
    {
        $form = strpos($html, 'class="yc-editor-form"');
        $phone = strpos($html, 'data-yc-editor-preview');
        $chunk = $side === 'form' ? substr($html, $form, $phone - $form) : substr($html, $phone);

        preg_match_all('/data-yc-part="([^"]+)"/', $chunk, $matches);

        return array_values(array_unique($matches[1]));
    }

    // ---------- Accessibility and empty previews (QA) ----------

    public function test_the_sheet_makes_the_rest_of_the_page_inert_while_open(): void
    {
        $js = (string) file_get_contents(public_path('js/editor-layout.js'));

        $this->assertStringContainsString("sibling.setAttribute('inert', '')", $js);
        $this->assertStringContainsString("el.removeAttribute('inert')", $js);
        $this->assertMatchesRegularExpression('/function open\(button\) \{.*?inertOutside\(col\);.*?\n    \}/s', $js, 'opening makes the page inert');
        $this->assertMatchesRegularExpression('/function close\(\) \{.*?restoreInert\(\);.*?\n    \}/s', $js, 'closing restores it');
        $this->assertStringContainsString("!sibling.hasAttribute('inert')", $js, 'leaves elements that were already inert alone');
    }

    public function test_the_step_indicator_names_every_step_for_screen_readers_and_marks_the_current_one(): void
    {
        foreach ([true, false] as $compact) {
            $html = view('onboarding.partials.steps', ['current' => 2, 'compact' => $compact])->render();

            $this->assertSame(1, substr_count($html, 'aria-current="step"'));
            $this->assertMatchesRegularExpression('/aria-current="step"\s*>.*?<span class="text-gray-900 sr-only sm:not-sr-only">Branding<\/span>/s', $html, 'current name: on screen from 640px, always for screen readers');
            $this->assertStringNotContainsString('hidden sm:inline', $html, 'no name hidden from screen readers');

            foreach (['Connect store', 'Template', 'Top-level categories', 'Store info', 'Finish'] as $other) {
                $this->assertMatchesRegularExpression('/<span class="sr-only'.($compact ? '' : ' sm:not-sr-only').'">'.$other.'<\/span>/', $html, $other);
            }
        }
    }

    public function test_an_empty_preview_leaves_no_empty_column_or_preview_button(): void
    {
        $html = Blade::render('<x-editor-layout><p>Form</p><x-slot:preview>  </x-slot:preview></x-editor-layout>');

        $this->assertStringContainsString('class="yc-editor yc-editor-no-preview"', $html);
        $this->assertStringNotContainsString('data-yc-editor-preview', $html);
        $this->assertStringNotContainsString('data-yc-editor-open', $html);

        $css = (string) file_get_contents(public_path('css/phone-frame.css'));
        $this->assertMatchesRegularExpression('/\.yc-editor\.yc-editor-no-preview \{\s*grid-template-columns: minmax\(0, 40rem\);/', $css);

        // Store details > Categories before the collections load: the form alone.
        $this->signIn();
        $html = $this->get('/admin/store-details')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="yc-editor yc-editor-no-preview"[^>]*data-store-categories|data-store-categories[^>]*class="yc-editor yc-editor-no-preview"/', $html);
        $this->assertStringNotContainsString('data-yc-editor-preview', $html);
        $this->assertStringNotContainsString('data-yc-editor-open', $html);
    }

    // ---------- Saving still works from the top bar ----------

    public function test_saving_works_on_each_editor_page(): void
    {
        $this->signIn();

        $home = Livewire::test(HomeScreen::class);
        $second = array_keys($home->get('data.sections'))[1];
        $home->set("data.sections.{$second}.data.visible", false)->call('save')->assertHasNoErrors();
        $this->assertFalse($this->tab->fresh()->draft_sections[1]['visible']);

        $welcome = Livewire::test(WelcomeScreens::class);
        $welcome->set('data.screens.'.array_key_first($welcome->get('data.screens')).'.title.en', 'Hello there')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('Hello there', $this->tenant->fresh()->welcome_screens_draft['screens'][0]['title']['en']);

        Livewire::test(EditLandingPage::class, ['record' => $this->page->id])
            ->set('data.title.en', 'Winter deals')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['en' => 'Winter deals'], $this->page->refresh()->editorContent()['title']);
    }

    public function test_staff_are_sent_to_clients_from_the_editors(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin/home-screen')->assertRedirect('/admin/clients');
        $this->get('/admin/welcome-screens')->assertRedirect('/admin/clients');
        $this->get("/admin/landing-pages/{$this->page->id}/edit")->assertRedirect('/admin/clients');
    }

    private function assertSharedLayout(string $html): void
    {
        $this->assertSame(1, preg_match_all('/data-yc-editor(?![-\w])/', $html), 'one editor layout');
        $this->assertSame(1, substr_count($html, 'data-yc-editor-preview'), 'one preview column');

        $form = strpos($html, 'class="yc-editor-form"');
        $preview = strpos($html, 'data-yc-editor-preview');
        $phone = strpos($html, 'class="yc-phone-box"');

        $this->assertNotFalse($form);
        $this->assertLessThan($preview, $form, 'form on the left');
        $this->assertNotFalse($phone);
        $this->assertGreaterThan($preview, $phone, 'the phone is in the preview column');
        $this->assertSame(1, substr_count($html, 'class="yc-phone-box"'), 'one phone');
        $this->assertNothingBeforeThePhone($html);
    }

    /** Inside the preview column the phone comes first: only wrappers (and style or font links) before it. */
    private function assertNothingBeforeThePhone(string $html): void
    {
        $column = strpos($html, 'data-yc-editor-preview');
        $phone = strrpos(substr($html, 0, strpos($html, 'class="yc-phone-box"')), '<');
        $before = substr($html, $column, $phone - $column);
        $before = substr($before, strpos($before, '>') + 1);
        $before = preg_replace(['/<style\b.*?<\/style>/s', '/<!--.*?-->/s', '/<link\b(?:[^>"\']|"[^"]*")*>/', '/<\/?div\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/'], '', $before);

        $this->assertDoesNotMatchRegularExpression('/<[a-z]/i', $before, 'no element before the phone');
        $this->assertSame('', trim(html_entity_decode(strip_tags($before))), 'no text before the phone');
    }
}
