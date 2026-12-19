<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Notifications;
use App\Livewire\HomeScreenPreview;
use App\Livewire\LandingPagePreview;
use App\Livewire\WelcomeScreensPreview;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Product;
use App\Services\Home\HomeStoreHealth;
use App\Services\LandingPages\LandingPagePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\LandingPageStore;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 8.16: the welcome and landing page phones draw what the app draws (the differences app QA M8.8 found).
 * Grocery's pill buttons with the theme's button text size, the 52 pt chip rows, Grocery's chips and grid, and
 * Fashion's product card (brand then name, or the name alone; the "% off" pill; the iOS back chevron).
 * These check what the markup carries (classes, words, order, theme variables), not pixels.
 */
class PreviewsFollowAppTest extends TestCase
{
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Storage::fake('public');
        $this->tenant = $this->landingClient('Acme');
        $this->actingAs($this->makeClient($this->tenant));
    }

    private function useTheme(string $key): void
    {
        $this->tenant->forceFill(['theme_id' => Theme::where('key', $key)->value('id')])->save();
    }

    private function showBrands(bool $show): void
    {
        AppConfiguration::updateOrCreate(['tenant_id' => $this->tenant->id], ['config' => ['basic' => ['show_brands' => $show]]]);
    }

    private static function slides(): array
    {
        return ['version' => 1, 'enabled' => true, 'preset' => 'carousel', 'screens' => array_map(fn (string $title): array => [
            'image' => ['url' => "https://cdn.example.com/{$title}.jpg", 'ratio' => 'welcome'],
            'title' => ['en' => $title],
            'text' => ['en' => "About {$title}"],
        ], ['One', 'Two', 'Three'])];
    }

    private static function landing(array $extra = []): array
    {
        return $extra + [
            'title' => ['en' => 'Back to school'],
            'banner' => ['image' => null, 'title' => ['en' => 'Ready for the new term'], 'cta' => ['label' => ['en' => 'Shop backpacks'], 'link' => ['type' => 'collection', 'value' => LandingPageStore::BACKPACKS]]],
            'product_scope' => ['categories' => [LandingPageStore::BACKPACKS], 'brands' => ['Atelier Noor']],
        ];
    }

    // ---------- Pages ----------

    public function test_both_pages_load_for_a_grocery_client(): void
    {
        $this->useTheme('grocery');
        $this->tenant->forceFill(['welcome_screens' => self::slides()])->save();
        $page = app(LandingPagePublisher::class)->create($this->tenant, 'back-to-school', self::landing(['banner' => null, 'sections' => [], 'starts_at' => null, 'ends_at' => null]));

        $this->get('/admin/welcome-screens')->assertOk()->assertSee('yc-welcome-grocery', false);
        $this->get("/admin/landing-pages/{$page->id}/edit")->assertOk()->assertSee('yc-landing-grocery', false);
    }

    public function test_staff_are_sent_to_clients(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin/welcome-screens')->assertRedirect('/admin/clients');
    }

    // ---------- Welcome screens ----------

    public function test_grocery_welcome_uses_the_pill_button_and_skip_in_the_button_text_style(): void
    {
        $this->useTheme('grocery');

        $html = Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::slides()])->html();

        $this->assertMatchesRegularExpression('/class="yc-phone-screen yc-welcome yc-welcome-grocery"/', $html);
        $this->assertMatchesRegularExpression('/class="yc-welcome-button yc-grocery-button"[^>]*>\s*Next/', $html);
        $this->assertMatchesRegularExpression('/class="yc-welcome-skip"[^>]*>\s*Skip/', $html);
        // The theme's button text style reaches the phone (Grocery: 14, weight 800).
        $this->assertStringContainsString('--yc-app-button-size: 14px', $html);
        $this->assertStringContainsString('--yc-app-weight-button: 800', $html);

        $single = Livewire::test(WelcomeScreensPreview::class, ['welcome' => ['version' => 1, 'enabled' => true, 'preset' => 'single_hero', 'screens' => [
            ['image' => null, 'title' => ['en' => 'Hi'], 'text' => ['en' => 'Welcome'], 'button_label' => ['en' => 'Start shopping']],
        ]]])->html();
        $this->assertMatchesRegularExpression('/class="yc-welcome-button yc-grocery-button"[^>]*>\s*Start shopping/', $single);
    }

    public function test_fashion_welcome_keeps_the_theme_button(): void
    {
        $html = Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::slides()])->html();

        $this->assertStringNotContainsString('yc-welcome-grocery', $html);
        $this->assertStringNotContainsString('yc-grocery-button', $html);
        $this->assertMatchesRegularExpression('/class="yc-welcome-button"[^>]*>\s*Next/', $html);
        // Fashion has no button text style: the app falls back to the label size.
        $this->assertStringNotContainsString('--yc-app-button-size', $html);
    }

    public function test_the_skip_and_button_sizes_come_from_theme_variables(): void
    {
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));

        $this->assertMatchesRegularExpression('/\.yc-welcome-grocery \.yc-welcome-skip \{\s*font-size: var\(--yc-app-button-size, var\(--yc-app-label-size/', $css);
        $this->assertMatchesRegularExpression('/\.yc-grocery-cta \{[^}]*font-size: var\(--yc-app-button-size, var\(--yc-app-label-size/s', $css);
        $this->assertMatchesRegularExpression('/\.yc-grocery-button-md \{[^}]*padding-inline: var\(--yc-app-space-lg/s', $css);
    }

    // ---------- Landing page ----------

    public function test_grocery_landing_draws_the_medium_pill_button_and_the_arrow(): void
    {
        $this->useTheme('grocery');

        $html = Livewire::test(LandingPagePreview::class, ['content' => self::landing()])->html();

        $this->assertMatchesRegularExpression('/class="yc-landing-cta yc-grocery-button yc-grocery-button-md"[^>]*>\s*Shop backpacks/', $html);
        $this->assertStringContainsString('class="yc-landing-back"', $html);
        $this->assertStringNotContainsString('yc-landing-back-ios', $html);
        // Grocery's own card, not Fashion's.
        $this->assertStringContainsString('data-grocery-card', $html);
        $this->assertStringNotContainsString('yc-landing-card-brand', $html);
        $this->assertStringNotContainsString('yc-landing-heart', $html);
    }

    // ---------- Grocery product card, categories and brands (shared drawing) ----------

    private static function rail(string $layout = 'card'): array
    {
        return ['id' => 'sec_rail', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => 'New arrivals'], 'source' => ['type' => 'collection', 'value' => LandingPageStore::BACKPACKS],
            'limit' => 6, 'layout' => $layout, 'see_all' => ['type' => 'collection', 'value' => LandingPageStore::BACKPACKS],
        ]];
    }

    private static function categories(string $layout = 'carousel', int $columns = 4): array
    {
        return ['id' => 'sec_cats', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => 'Shop by category'], 'layout' => $layout, 'columns' => $columns, 'show_view_all' => true,
            'items' => [
                ['title' => ['en' => 'Backpacks'], 'image' => ['url' => 'https://cdn.example.com/b.jpg', 'ratio' => 'tile'], 'link' => ['type' => 'category', 'value' => LandingPageStore::BACKPACKS]],
                ['title' => ['en' => 'Uniforms'], 'link' => ['type' => 'category', 'value' => LandingPageStore::UNIFORMS]],
            ],
        ]];
    }

    private static function brands(): array
    {
        return ['id' => 'sec_brands', 'type' => 'shop_by_brand', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => 'Top brands'],
            'items' => [
                ['title' => ['en' => 'Atelier Noor'], 'image' => ['url' => 'https://cdn.example.com/noor.png', 'ratio' => 'logo'], 'link' => ['type' => 'brand', 'value' => 'Atelier Noor']],
                ['title' => ['en' => 'Sahara Studio'], 'link' => ['type' => 'brand', 'value' => 'Sahara Studio']],
            ],
        ]];
    }

    /** The rendered HTML without Livewire's block markers, so the order of elements can be read. */
    private static function markup(string $html): string
    {
        return str_replace(['<!--[if BLOCK]><![endif]-->', '<!--[if ENDBLOCK]><![endif]-->'], '', $html);
    }

    public function test_grocery_landing_cards_are_the_apps_grocery_card(): void
    {
        $this->useTheme('grocery');
        $this->brandedCanvasOnSale();

        $html = self::markup(Livewire::test(LandingPagePreview::class, ['content' => self::landing()])->html());

        $this->assertSame(2, substr_count($html, 'data-grocery-card'));
        // On sale: the "% Off" label, the heart, the "+", then name, pack size, price and the old price, in that order.
        $this->assertMatchesRegularExpression('/data-grocery-card>.*?<span class="yc-grocery-card-off">24% Off<\/span>.*?yc-grocery-card-heart.*?yc-grocery-card-add.*?<span class="yc-grocery-card-name">Atelier Noor Canvas backpack<\/span>\s*<span class="yc-grocery-card-unit"><bdi>S<\/bdi><\/span>\s*<span class="yc-grocery-card-price">AED 189.00<\/span>\s*<s class="yc-grocery-card-was">AED 249.00<\/s>/s', $html);
        // Not on sale: no label and no old price.
        $this->assertSame(1, substr_count($html, 'yc-grocery-card-off'));
        $this->assertSame(1, substr_count($html, 'yc-grocery-card-was'));
    }

    public function test_grocery_home_rows_use_the_grocery_card_and_the_view_all_pill(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::rail()]])->html());

        $this->assertMatchesRegularExpression('/class="yc-app-section yc-app-product-rail yc-app-grocery"/', $html);
        $this->assertSame(3, substr_count($html, 'data-grocery-card'));
        $this->assertStringContainsString('<span class="yc-grocery-view-all">View All</span>', $html);
        $this->assertStringNotContainsString('class="yc-app-card', $html);
    }

    public function test_fashion_home_rows_keep_the_fashion_card(): void
    {
        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::rail(), self::categories(), self::brands()]])->html());

        $this->assertStringNotContainsString('data-grocery-card', $html);
        $this->assertStringNotContainsString('yc-app-grocery', $html);
        $this->assertStringContainsString('class="yc-app-card', $html);
        $this->assertStringContainsString('yc-app-tile-category', $html);
        $this->assertStringContainsString('yc-app-tile-logo', $html);
    }

    public function test_grocery_categories_are_small_tiles_with_the_name_under_them(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::categories()]])->html());

        $this->assertMatchesRegularExpression('/class="yc-grocery-categories yc-app-row" data-layout="carousel"/', $html);
        $this->assertMatchesRegularExpression('/<div class="yc-grocery-category">\s*<div class="yc-grocery-category-media">\s*<img src="https:\/\/cdn.example.com\/b.jpg"[^>]*>\s*<\/div>\s*<span class="yc-grocery-category-name">Backpacks<\/span>/', $html);
        // "View all" is the last tile, with the arrow and the app's words.
        $this->assertMatchesRegularExpression('/yc-grocery-category-all.*yc-grocery-category-arrow.*<span class="yc-grocery-category-name">View All Categories<\/span>/s', $html);
        $this->assertStringNotContainsString('yc-app-tile-category', $html);
        $this->assertStringNotContainsString('yc-app-tile-over', $html);
    }

    public function test_grocery_categories_in_three_columns_are_cards_with_the_name_inside(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::categories('grid', 3)]])->html());

        $this->assertMatchesRegularExpression('/class="yc-grocery-categories yc-grocery-categories-grid yc-app-pad yc-grocery-categories-cards" data-layout="grid" data-columns="3"/', $html);
        $this->assertMatchesRegularExpression('/<div class="yc-grocery-category yc-grocery-category-card">\s*<div class="yc-grocery-category-media">\s*<img[^>]*>\s*<span class="yc-grocery-category-name">Backpacks<\/span>\s*<\/div>/', $html);
    }

    public function test_grocery_brands_are_white_logo_cards_without_a_name_under_them(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::brands()]])->html());

        $this->assertMatchesRegularExpression('/class="yc-grocery-brands yc-app-pad" data-layout="grid"/', $html);
        $this->assertMatchesRegularExpression('/<div class="yc-grocery-brand">\s*<img src="https:\/\/cdn.example.com\/noor.png" alt="Atelier Noor"/', $html);
        // Without a logo the name sits inside the card.
        $this->assertMatchesRegularExpression('/<div class="yc-grocery-brand">\s*<span class="yc-grocery-brand-name">Sahara Studio<\/span>/', $html);
        $this->assertStringNotContainsString('yc-app-tile-logo', $html);
    }

    public function test_grocery_landing_sections_use_the_grocery_drawing_too(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(LandingPagePreview::class, ['content' => self::landing(['sections' => [self::categories(), self::brands(), self::rail()]])])->html());

        $this->assertStringContainsString('yc-grocery-categories', $html);
        $this->assertStringContainsString('yc-grocery-brands', $html);
        // The row's three backpacks and the grid's two Atelier Noor ones.
        $this->assertSame(5, substr_count($html, 'data-grocery-card'));
    }

    public function test_in_app_message_buttons_are_the_grocery_pill_for_grocery_and_the_theme_button_otherwise(): void
    {
        $form = ['title' => ['en' => 'Winter sale'], 'message' => ['en' => 'Up to 50% off'], 'button_label' => ['en' => 'Shop now']];

        $fashion = Livewire::test(Notifications::class)->fillForm($form)->html();
        $this->assertMatchesRegularExpression('/class="yc-welcome-button yc-inapp-button"[^>]*>Shop now/', $fashion);

        $this->useTheme('grocery');
        $grocery = Livewire::test(Notifications::class)->fillForm($form)->html();
        $this->assertMatchesRegularExpression('/class="yc-welcome-button yc-grocery-button yc-inapp-button"[^>]*>Shop now/', $grocery);
    }

    private static function hero(string $style = 'full'): array
    {
        $slide = fn (string $title, ?string $cta) => array_filter([
            'image' => ['url' => "https://cdn.example.com/{$title}.jpg", 'ratio' => 'hero'],
            'badge' => ['en' => 'New'], 'title' => ['en' => $title], 'cta_label' => $cta ? ['en' => $cta] : null,
            'link' => ['type' => 'collection', 'value' => LandingPageStore::BACKPACKS],
        ]);

        return ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => [
            'style' => $style, 'slides' => [$slide('Fresh from the farm', 'Order now'), $slide('Weekly offers', null)],
        ]];
    }

    private static function promo(): array
    {
        return ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
            'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'], 'title' => ['en' => 'Ramadan essentials'],
            'text' => ['en' => 'Stock up'], 'cta_label' => ['en' => 'Shop'], 'link' => ['type' => 'collection', 'value' => LandingPageStore::BACKPACKS],
        ]];
    }

    private static function tiles(string $labels = 'below'): array
    {
        return ['id' => 'sec_tiles', 'type' => 'tile_rail', 'version' => 1, 'visible' => true, 'props' => [
            'label_style' => $labels, 'items' => [
                ['image' => ['url' => 'https://cdn.example.com/deals.jpg', 'ratio' => 'tile_portrait'], 'title' => ['en' => 'Deals'], 'link' => ['type' => 'collection', 'value' => LandingPageStore::BACKPACKS]],
            ],
        ]];
    }

    public function test_grocery_hero_is_a_rounded_slide_with_the_yellow_pill_and_dots_on_the_picture(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::hero()]])->html());

        $this->assertMatchesRegularExpression('/class="yc-grocery-hero yc-app-pad" data-style="full"/', $html);
        $this->assertSame(1, substr_count($html, 'class="yc-grocery-hero-slide'));
        $this->assertMatchesRegularExpression('/<span class="yc-grocery-hero-badge">New<\/span>\s*<h3 class="yc-grocery-hero-title">Fresh from the farm<\/h3>\s*<span class="yc-grocery-button yc-grocery-button-xs yc-grocery-button-tertiary">Order now<\/span>/', $html);
        $this->assertSame(2, preg_match_all('/class="yc-grocery-hero-dot( yc-grocery-hero-dot-on)?"/', $html));
        $this->assertStringNotContainsString('yc-app-hero-text', $html);
    }

    public function test_grocery_peek_hero_shows_the_next_slide_without_dots(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::hero('peek')]])->html());

        $this->assertMatchesRegularExpression('/class="yc-grocery-hero yc-grocery-hero-peek" data-style="peek"/', $html);
        $this->assertSame(2, substr_count($html, 'class="yc-grocery-hero-slide'));
        $this->assertStringNotContainsString('yc-grocery-hero-dot', $html);
    }

    public function test_grocery_promo_banner_is_the_picture_only(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::promo()]])->html());

        $this->assertMatchesRegularExpression('/<div class="yc-grocery-promo yc-app-pad">\s*<div class="yc-app-media yc-app-ratio-banner">\s*<img src="https:\/\/cdn.example.com\/promo.jpg" alt="Ramadan essentials"/', $html);
        $this->assertStringNotContainsString('yc-app-promo-text', $html);
        $this->assertStringNotContainsString('>Stock up<', $html);
    }

    public function test_fashion_keeps_its_hero_and_promo_banner(): void
    {
        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::hero(), self::promo()]])->html());

        $this->assertStringContainsString('class="yc-app-hero"', $html);
        $this->assertStringContainsString('yc-app-promo-text', $html);
        $this->assertStringNotContainsString('yc-grocery-', $html);
    }

    public function test_grocery_compact_rows_are_thumbnails_with_the_small_plus(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::rail('compact')]])->html());

        $this->assertSame(3, substr_count($html, 'data-grocery-thumb'));
        $this->assertMatchesRegularExpression('/<div class="yc-grocery-thumb" data-grocery-thumb>\s*<span class="yc-grocery-thumb-media">\s*<\/span>\s*<span class="yc-grocery-thumb-add"/', $html);
        $this->assertStringNotContainsString('yc-app-card-compact', $html);
        $this->assertStringNotContainsString('data-grocery-card', $html);
    }

    public function test_tile_labels_are_the_apps_label_and_grocery_sections_sit_in_its_layout(): void
    {
        $this->useTheme('grocery');

        $html = self::markup(Livewire::test(HomeScreenPreview::class, ['sections' => [self::tiles(), self::promo()]])->html());

        $this->assertMatchesRegularExpression('/<span class="yc-app-label yc-app-tile-label">Deals<\/span>/', $html);
        // Every Grocery section takes Grocery's gutter and banner radius.
        $this->assertSame(2, substr_count($html, 'yc-app-grocery"'));
    }

    public function test_the_grocery_card_reads_the_theme_shadow_and_surface_variant(): void
    {
        $this->useTheme('grocery');

        $html = Livewire::test(LandingPagePreview::class, ['content' => self::landing()])->html();

        $this->assertStringContainsString('--yc-app-shadow-card: 0px 4px 7px -1px #6363630A', $html);
        $this->assertStringContainsString('--yc-app-surface-variant: #E9E9E9', $html);
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));
        $this->assertMatchesRegularExpression('/\.yc-grocery-card \{[^}]*box-shadow: var\(--yc-app-shadow-card/s', $css);
    }

    public function test_grocery_chips_sit_on_the_surface_at_the_label_size(): void
    {
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));

        $this->assertMatchesRegularExpression('/\.yc-landing-grocery \.yc-landing-chip \{[^}]*background-color: var\(--yc-app-surface\);[^}]*font-size: var\(--yc-app-label-size/s', $css);
        $this->assertMatchesRegularExpression('/\.yc-landing-chip \{[^}]*font-weight: 400;/s', $css);
    }

    public function test_fashion_landing_has_the_ios_back_chevron_and_the_theme_button(): void
    {
        $html = Livewire::test(LandingPagePreview::class, ['content' => self::landing()])->html();

        $this->assertStringContainsString('yc-landing-back yc-landing-back-ios', $html);
        $this->assertMatchesRegularExpression('/class="yc-landing-cta"[^>]*>\s*Shop backpacks/', $html);
    }

    public function test_fashion_card_shows_the_name_alone_when_brands_are_off(): void
    {
        $html = Livewire::test(LandingPagePreview::class, ['content' => self::landing()])->html();

        $this->assertMatchesRegularExpression('/class="yc-landing-card-title yc-landing-card-title-2">Canvas backpack</', $html);
        $this->assertStringNotContainsString('yc-landing-card-brand', $html);
        $this->assertStringNotContainsString('yc-landing-card-name', $html);
    }

    public function test_fashion_card_shows_the_brand_then_the_name_when_brands_show(): void
    {
        $this->showBrands(true);

        $html = Livewire::test(LandingPagePreview::class, ['content' => self::landing()])->html();

        $this->assertMatchesRegularExpression('/<span class="yc-landing-card-brand">Atelier Noor<\/span>\s*<span class="yc-landing-card-name">Canvas backpack<\/span>/', $html);
        $this->assertStringNotContainsString('yc-landing-card-title', $html);
    }

    /** The store's canvas backpack named with its brand in front and on sale (AED 189 instead of 249). */
    private function brandedCanvasOnSale(): void
    {
        $canvas = $this->store->products['p-canvas'];
        $this->store->products['p-canvas'] = new Product(
            id: $canvas->id, title: 'Atelier Noor Canvas backpack', slug: $canvas->slug, brand: $canvas->brand,
            minPrice: $canvas->minPrice, maxPrice: $canvas->maxPrice, compareAtPrice: new Money(24900, 'AED'),
            variants: $canvas->variants, collectionIds: $canvas->collectionIds, brandId: $canvas->brandId,
        );
    }

    public function test_the_name_under_the_brand_leaves_the_brand_out(): void
    {
        $this->showBrands(true);
        $this->brandedCanvasOnSale();

        $html = Livewire::test(LandingPagePreview::class, ['content' => self::landing()])->html();

        // As the app's productSubtitleWithoutBrand: the brand's first mention is taken out of the name.
        $this->assertMatchesRegularExpression('/<span class="yc-landing-card-brand">Atelier Noor<\/span>\s*<span class="yc-landing-card-name">Canvas backpack<\/span>/', $html);
    }

    public function test_a_product_on_sale_gets_the_percent_off_pill_in_the_preview_language(): void
    {
        $this->brandedCanvasOnSale();

        $preview = Livewire::test(LandingPagePreview::class, ['content' => self::landing()]);

        // 189 instead of 249: 24% off (rounded, as the app), on that card only.
        $this->assertSame(1, substr_count($preview->html(), 'class="yc-landing-off"'));
        $preview->assertSeeHtml('<span class="yc-landing-off">24% off</span>');

        $preview->call('setLocale', 'ar')->assertSeeHtml('<span class="yc-landing-off">24% خصم</span>');
    }

    public function test_samples_on_sale_get_the_pill_too(): void
    {
        HomeStoreHealth::markDown($this->tenant->id, 'test outage');

        // Sample "Linen wrap dress": 320 instead of 400.
        Livewire::test(LandingPagePreview::class, ['content' => self::landing()])
            ->assertSeeHtml('<span class="yc-landing-off">20% off</span>');
    }

    public function test_the_card_price_and_pill_follow_the_theme(): void
    {
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));

        // The price at the label size in the price weight; the pill straddles the picture's bottom edge.
        $this->assertMatchesRegularExpression('/\.yc-landing-card-price \{\s*font-size: var\(--yc-app-label-size, 12px\);\s*font-weight: var\(--yc-app-weight-price/', $css);
        $this->assertMatchesRegularExpression('/\.yc-landing-off \{[^}]*bottom: 0;[^}]*transform: translate\(-50%, 50%\);/s', $css);
    }

    public function test_arrows_and_back_icons_mirror_in_arabic_as_the_app_does(): void
    {
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));

        // Flutter's arrow icons mirror in RTL; the View All tile arrow and the landing back icon do too.
        $this->assertMatchesRegularExpression('/\[dir="rtl"\] \.yc-grocery-category-arrow svg,\s*\[dir="rtl"\] \.yc-landing-back \{\s*transform: scaleX\(-1\);/', $css);
    }
}
