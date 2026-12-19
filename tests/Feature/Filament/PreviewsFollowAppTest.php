<?php

namespace Tests\Feature\Filament;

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
        // Grocery's own card: the "+" and the title, no Fashion pill or brand line.
        $this->assertStringContainsString('yc-landing-add', $html);
        $this->assertStringNotContainsString('yc-landing-card-brand', $html);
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
}
