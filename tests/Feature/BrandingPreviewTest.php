<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\Branding;
use App\Http\Controllers\Onboarding\BrandingController;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Branding\BrandingPreview;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\ChoosesTemplate;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\StoresAppAssets;
use Tests\TestCase;

/**
 * Card 8.6: the sign-up Branding step and the Branding page show the same phone, on the shared editor
 * layout (card 8.5): the client's Home with their name, logo and colours as the form holds them, and a
 * switch to Product, Cart and App icon. Colour fields and the parts of the phone that use the colour
 * share linked-editing keys.
 */
class BrandingPreviewTest extends TestCase
{
    use ChoosesTemplate;
    use MakesPortalUsers;
    use RefreshDatabase;
    use StoresAppAssets;

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();

        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        // A theme whose prices follow the secondary colour and buttons and the selected tab the primary.
        $theme = Theme::where('key', 'fashion')->firstOrFail();
        $tokens = $theme->tokens;
        $tokens['color_roles'] = ['selected_tab' => 'primary', 'price' => 'secondary', 'button' => 'primary'];
        $theme->forceFill(['tokens' => $tokens])->save();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => $theme->id,
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
        ]);
        $this->seedConfig($this->tenant, ['basic' => ['app_name' => 'Acme Shop', 'primary_color' => '#112233', 'secondary_color' => '#AA5500']]);

        HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections_source' => HomeTab::SOURCE_V2,
            'sections' => [
                ['id' => 'starter-1', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => [
                    ['image' => null, 'title' => ['en' => 'The winter edit'], 'cta_label' => ['en' => 'Shop now']],
                ]]],
                ['id' => 'starter-2', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
                    'title' => ['en' => 'New in'], 'source' => ['type' => 'newest'], 'limit' => 4,
                ]],
                ['id' => 'starter-3', 'type' => 'promo_banner', 'version' => 1, 'visible' => false, 'props' => ['title' => ['en' => 'Hidden banner']]],
            ],
        ]);
    }

    private function signIn(): void
    {
        $this->actingAs($this->makeClient($this->tenant));
    }

    // ---------- Both pages on the shared layout, with the keys ----------

    public function test_the_branding_page_is_on_the_shared_layout_with_the_preview_keys(): void
    {
        $this->signIn();

        $html = $this->get('/admin/branding')->assertOk()->getContent();

        $this->assertOneLayoutAndPhone($html);
        $this->assertStringContainsString('data-yc-editor data-yc-editor-lift', $html, 'the phone starts level with the page title');
        $this->assertLessThan(strpos($html, 'id="form.basic.app_name"'), strpos($html, 'yc-editor-bar'), 'Save sits at the top of the form');
        $this->assertStringContainsString('yc-editor-preview-action', $html, 'Preview button for small screens');

        $this->assertSame(['app-name', 'logo', 'color-primary', 'color-secondary', 'app-icon', 'splash'], $this->parts($html, 'form'));
        $this->assertPhoneKeys($this->parts($html, 'phone'));
        $this->assertStringContainsString('data-yc-hover', $html, 'hovering a field outlines its parts');
    }

    public function test_the_sign_up_step_is_on_the_shared_layout_with_the_same_keys(): void
    {
        $html = $this->get(BrandingController::signedShowUrl($this->tenant))->assertOk()->getContent();

        $this->assertOneLayoutAndPhone($html);
        $this->assertSame(['app-name', 'logo', 'color-primary', 'color-secondary', 'app-icon', 'splash'], $this->parts($html, 'form'));
        $this->assertPhoneKeys($this->parts($html, 'phone'));
        $this->assertStringContainsString('js/branding-preview.js', $html);

        foreach (['name', 'logo', 'primary', 'secondary', 'icon', 'splash'] as $input) {
            $this->assertStringContainsString('data-yc-brand-input="'.$input.'"', $html, "the {$input} field moves the phone");
        }
    }

    public function test_both_pages_draw_the_same_phone(): void
    {
        $this->seedConfig($this->tenant, ['basic' => ['logo' => 'https://cdn.example.com/logo.png']]);
        $wizard = $this->get(BrandingController::signedShowUrl($this->tenant))->getContent();
        $this->signIn();
        $portal = $this->get('/admin/branding')->getContent();

        foreach ([$wizard, $portal] as $html) {
            $this->assertStringContainsString('data-yc-brand-preview', $html);
            $this->assertSame(1, substr_count($html, 'data-yc-brand-preview'));
        }

        $this->assertSame($this->phoneMarkup($wizard), $this->phoneMarkup($portal), 'one drawing, the same output for the same values');
    }

    /** Colour roles carry the key of the brand colour they follow: buttons and the selected tab primary, prices secondary. */
    public function test_colour_parts_follow_the_theme_roles(): void
    {
        $this->signIn();
        $html = $this->get('/admin/branding')->getContent();
        $phone = substr($html, strpos($html, 'data-yc-editor-preview'));

        $this->assertMatchesRegularExpression('/class="yc-app-button"\s+data-yc-part="color-primary"/', $phone, 'Home hero button');
        $this->assertMatchesRegularExpression('/class="yc-app-price"\s+data-yc-part="color-secondary"/', $phone, 'Home rail prices');
        $this->assertMatchesRegularExpression('/class="yc-brand-tab yc-brand-tab-on" data-tab="home"\s+data-yc-part="color-primary"/', $phone, 'selected tab');
        $this->assertMatchesRegularExpression('/class="yc-app-button yc-brand-button-block"\s+data-yc-part="color-primary">ADD TO BAG/', $phone);
        $this->assertStringNotContainsString('data-yc-part="section-', $phone, 'Branding edits no section');

        $theme = Theme::where('key', 'fashion')->first();
        $tokens = $theme->tokens;
        $tokens['color_roles']['price'] = 'text_primary';
        $tokens['color_roles']['button'] = 'secondary';
        $theme->forceFill(['tokens' => $tokens])->save();

        $parts = BrandingPreview::colorParts($theme->fresh());
        $this->assertNull($parts['price'], 'a price in the text colour follows no brand colour');
        $this->assertSame('color-secondary', $parts['button']);
    }

    // ---------- Live: the phone follows the form, before saving ----------

    public function test_the_page_phone_shows_unsaved_form_values(): void
    {
        $this->signIn();

        $page = Livewire::test(Branding::class)
            ->set('data.basic.app_name', 'Brand New Name')
            ->set('data.basic.primary_color', '#0A7E3C')
            ->set('data.app_splash_color', '#0F1626');

        $html = $page->html();
        $this->assertMatchesRegularExpression('/data-yc-brand="name"[^>]*>Brand New Name</', $html);
        $this->assertStringContainsString('--yc-app-primary: #0A7E3C', $html);
        $this->assertStringContainsString('--yc-brand-splash: #0F1626', $html);

        // Nothing saved yet.
        $this->assertSame('Acme Shop', AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config['basic']['app_name']);

        $page->call('save')->assertHasNoFormErrors();
        $basic = AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config['basic'];
        $this->assertSame('Brand New Name', $basic['app_name']);
        $this->assertSame('#0A7E3C', strtoupper($basic['primary_color']));
    }

    public function test_the_fields_that_move_the_phone_update_it_live(): void
    {
        $this->signIn();

        $fields = Livewire::test(Branding::class)->instance()->form->getFlatFields();

        foreach (['basic.app_name', 'basic.logo', 'basic.primary_color', 'basic.secondary_color', 'app-assets.app_icon', 'app-assets.app_splash', 'app-assets.app_splash_color'] as $name) {
            $this->assertTrue($fields[$name]->isLive(), "{$name} redraws the phone");
        }
    }

    public function test_a_new_logo_and_icon_show_before_saving(): void
    {
        $this->signIn();

        $html = Livewire::test(Branding::class)
            ->set('data.basic.logo', [UploadedFile::fake()->image('logo.png', 200, 200)])
            ->set('data.app_icon', [UploadedFile::fake()->createWithContent('icon.png', AppAssetsSettingsTest::png(1024, 1024))])
            ->html();

        $this->assertMatchesRegularExpression('/class="yc-brand-logo" data-yc-brand="logo" data-yc-part="logo" src="[^"]*preview-file[^"]*"/', $html, 'the new logo, from its upload');
        $this->assertMatchesRegularExpression('/data-yc-brand="icon" src="[^"]*preview-file[^"]*"/', $html, 'the new icon, from its upload');
    }

    public function test_another_clients_file_is_never_drawn(): void
    {
        $this->signIn();
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);

        $html = Livewire::test(Branding::class)
            ->set('data.app_icon', [$other->appAssetsFolder().'/icon.png'])
            ->html();

        $this->assertStringNotContainsString($other->appAssetsFolder(), $html);
    }

    // ---------- The five views, drawn as the app draws them ----------

    public function test_each_of_the_five_views_renders(): void
    {
        $this->signIn();
        $html = $this->get('/admin/branding')->getContent();

        foreach (['home', 'product', 'cart', 'sign-in', 'icon'] as $view) {
            $this->assertSame(1, substr_count($html, 'data-yc-brand-view="'.$view.'"'), $view);
        }

        // The switch: a radio group, Home chosen, one stop on the tab order.
        $this->assertMatchesRegularExpression('/role="radiogroup" aria-label="Show in the preview"/', $html);
        preg_match_all('/data-yc-brand-show="([\w-]+)" aria-checked="(true|false)" tabindex="(-?\d)">([^<]+)</', $html, $options, PREG_SET_ORDER);
        $this->assertSame(['home', 'product', 'cart', 'sign-in', 'icon'], array_column($options, 1));
        $this->assertSame(['Home', 'Product', 'Cart', 'Sign in', 'App icon'], array_column($options, 4));
        $this->assertSame(['true', 'false', 'false', 'false', 'false'], array_column($options, 2));
        $this->assertSame(['0', '-1', '-1', '-1', '-1'], array_column($options, 3));

        $view = fn (string $name): string => $this->phoneView($html, $name);

        // Home: the app's header (greeting, heart, search, the store's top-level categories as tabs), then the
        // client's own Home (hidden sections left out). No invented app bar with the logo or name.
        $this->assertMatchesRegularExpression('/yc-brand-greeting-prefix">Good <\/span>(morning|afternoon|evening)!/', $view('home'));
        $this->assertMatchesRegularExpression('/class="yc-brand-search">.*?<span>Search<\/span>/s', $view('home'));
        $this->assertMatchesRegularExpression('/yc-brand-category-tab yc-brand-category-tab-on"\s+data-yc-part="color-primary"\s*>Women</', $view('home'), 'the store\'s first top-level category, selected');
        $this->assertStringContainsString('The winter edit', $view('home'));
        $this->assertStringContainsString('New in', $view('home'));
        $this->assertStringNotContainsString('Hidden banner', $view('home'));
        $this->assertStringNotContainsString('yc-app-topbar', $view('home'));
        $this->assertStringNotContainsString('Acme Shop', $view('home'));
        $this->assertStringNotContainsString('data-yc-part="logo"', $view('home'));

        // Product and Cart: the store's own products (connected), newest first.
        $this->assertStringContainsString('ADD TO BAG', $view('product'));
        $this->assertStringContainsString('Linen Shirt', $view('product'));
        $this->assertStringContainsString('AED 149.00', $view('product'));
        $this->assertStringContainsString('Including VAT', $view('product'));
        $this->assertStringContainsString('Available Options', $view('product'));
        $this->assertStringNotContainsString('Sample product', $view('product'));
        $this->assertStringContainsString('Your Bag', $view('cart'));
        $this->assertSame(2, substr_count($view('cart'), 'yc-brand-cart-line"'));
        $this->assertStringContainsString('AED 238.50', $view('cart'), 'total of the two products in the bag');
        $this->assertStringContainsString('PROCEED TO CHECKOUT', $view('cart'));

        // Sign in: the app's Log In / Register screen; no logo saved yet, so none (the app shows none either).
        $this->assertStringContainsString('Log In / Register', $view('sign-in'));
        $this->assertStringContainsString('LOG IN', $view('sign-in'));
        $this->assertMatchesRegularExpression('/<img class="yc-brand-logo" data-yc-brand="logo" data-yc-part="logo" src="" alt=""\s+hidden\s*>/', $view('sign-in'));

        // App icon: the home screen, the name under the icon, no splash without one.
        $this->assertMatchesRegularExpression('/yc-ios-label" data-yc-brand="name"[^>]*>Acme Shop</', $view('icon'));
        $this->assertGreaterThanOrEqual(5, substr_count($view('icon'), 'yc-ios-generic'));
        $this->assertMatchesRegularExpression('/data-yc-brand-splash-toggle aria-pressed="false"\s+hidden/', $html);
    }

    /** The app draws the logo as it is (DynamicLogo passes no colour filter), only on the sign-in screen here. */
    public function test_the_logo_shows_only_where_the_app_shows_it_in_its_own_colours(): void
    {
        $this->seedConfig($this->tenant, ['basic' => ['logo' => 'https://cdn.example.com/logo.png']]);
        $this->signIn();
        $html = $this->get('/admin/branding')->getContent();
        $phone = substr($html, strpos($html, 'data-yc-editor-preview'));

        $this->assertSame(1, substr_count($phone, 'data-yc-part="logo"'), 'one place: the sign-in screen');
        $this->assertMatchesRegularExpression('/<img class="yc-brand-logo" data-yc-brand="logo" data-yc-part="logo" src="https:\/\/cdn\.example\.com\/logo\.png" alt=""\s*>/', $this->phoneView($html, 'sign-in'), 'a plain image');

        $css = (string) file_get_contents(public_path('css/phone-frame.css'));
        preg_match('/\.yc-brand-logo \{[^}]*\}/', $css, $rule);
        $this->assertStringNotContainsString('mask', $rule[0], 'not tinted');
        $this->assertStringNotContainsString('--yc-brand-logo', $css);

        // The client is told where it shows, on both pages.
        $hint = 'Shown at the top of the sign-in screen and the account tab. A PNG with a transparent background looks best.';
        $this->assertStringContainsString($hint, $html);
        $this->assertStringContainsString($hint, $this->get(BrandingController::signedShowUrl($this->tenant))->getContent());
    }

    public function test_product_and_cart_use_samples_when_the_store_cannot_be_read(): void
    {
        $this->tenant->forceFill(['commerce_platform' => 'shopify', 'shopify_shop_domain' => null])->save();
        $this->signIn();

        $html = $this->get('/admin/branding')->assertOk()->getContent();

        $this->assertStringContainsString('Linen wrap dress', $this->phoneView($html, 'product'));
        $this->assertStringContainsString('Sample product', $this->phoneView($html, 'product'));
        $this->assertStringContainsString('20% OFF', $this->phoneView($html, 'product'));
        $this->assertStringContainsString('AED 505.00', $this->phoneView($html, 'cart'), 'two sample products: 320 + 185');
        $this->assertMatchesRegularExpression('/yc-brand-category-tab-on"[^>]*>Women</', $this->phoneView($html, 'home'), 'sample tabs');
    }

    public function test_samples_are_priced_in_the_clients_currency(): void
    {
        $this->tenant->forceFill(['commerce_platform' => 'shopify', 'shopify_shop_domain' => null])->save();
        $this->seedConfig($this->tenant, ['checkout' => ['currency' => 'KWD']]);
        $this->signIn();

        $html = $this->get('/admin/branding')->getContent();

        $this->assertStringContainsString('KWD 320.000', $this->phoneView($html, 'product'), 'three decimals for KWD');
        $this->assertStringContainsString('KWD 505.000', $this->phoneView($html, 'cart'));
        $this->assertStringNotContainsString('AED', $this->phoneView($html, 'cart'));
    }

    public function test_an_arabic_first_client_sees_the_apps_arabic_words_right_to_left(): void
    {
        $this->tenant->forceFill([
            'commerce_platform' => 'shopify', 'shopify_shop_domain' => null,
            'languages' => [['code' => 'ar', 'name' => 'العربية'], ['code' => 'en', 'name' => 'English']],
            'default_language' => 'ar',
        ])->save();
        $this->signIn();

        $html = $this->get('/admin/branding')->getContent();

        $this->assertMatchesRegularExpression('/class="yc-phone-screen yc-brand-screen"[^>]*dir="rtl"[^>]*lang="ar"|dir="rtl"[^>]*lang="ar"[^>]*class="yc-phone-screen yc-brand-screen"/', $html);
        $this->assertStringContainsString('أضف إلى الحقيبة', $this->phoneView($html, 'product'));
        $this->assertStringContainsString('حقيبتك', $this->phoneView($html, 'cart'));
        $this->assertStringContainsString('المتابعة إلى الدفع', $this->phoneView($html, 'cart'));
        $this->assertStringContainsString('البحث', $this->phoneView($html, 'home'));
        $this->assertStringContainsString('الرئيسية', $this->phoneView($html, 'home'), 'tab bar');
        $this->assertStringContainsString('تسجيل الدخول / إنشاء حساب', $this->phoneView($html, 'sign-in'));
        $this->assertStringNotContainsString('ADD TO BAG', $html);
    }

    public function test_every_phone_word_has_an_arabic_translation(): void
    {
        $this->assertSame(array_keys(trans('storefront.screens', [], 'en')), array_keys(trans('storefront.screens', [], 'ar')));
    }

    public function test_a_grocery_client_sees_the_grocery_home_header(): void
    {
        $this->tenant->forceFill(['theme_id' => Theme::where('key', 'grocery')->value('id')])->save();
        $this->seedConfig($this->tenant, ['store' => ['delivery_eta_text' => 'Delivery in 30 minutes']]);
        $this->signIn();

        $home = $this->phoneView($this->get('/admin/branding')->getContent(), 'home');

        $this->assertStringContainsString('yc-brand-grocery-bar', $home);
        $this->assertStringContainsString('Search groceries, bakery…', $home);
        $this->assertStringContainsString('Delivery in 30 minutes', $home);
        // Grocery's default is one Home screen for everyone (card 8.7): the tabs row is drawn hidden.
        $this->assertMatchesRegularExpression('/class="yc-brand-category-tabs" data-yc-home-tabs hidden>(?:\s|<!--.*?-->)*<\/div>/', $home, 'no category tabs on Grocery');
        $this->assertStringNotContainsString('yc-brand-greeting', $home);
    }

    /** Grocery draws its own product page, basket and tab bar (lib/Themes/grocery), not Fashion's. */
    public function test_a_grocery_client_sees_the_grocery_product_basket_and_tab_bar(): void
    {
        $this->tenant->forceFill(['theme_id' => Theme::where('key', 'grocery')->value('id'), 'commerce_platform' => 'shopify', 'shopify_shop_domain' => null])->save();
        $this->seedConfig($this->tenant, ['store' => ['delivery_eta_text' => 'Delivery in 30 minutes']]);
        $this->signIn();
        $html = $this->get('/admin/branding')->getContent();

        $product = $this->phoneView($html, 'product');
        $this->assertStringContainsString('Fresh strawberries 250 g', $product);
        $this->assertMatchesRegularExpression('/class="yc-grocery-price-currency">AED <\/span>14\.50/', $product, 'currency small before the amount');
        $this->assertStringContainsString('19% Off', $product);
        // Its description, three lines, with Read More because it is over 120 characters (grocery_pdp_view.dart).
        $this->assertMatchesRegularExpression('/class="yc-app-body yc-grocery-description">Sweet, juicy strawberries/', $product);
        $this->assertStringContainsString('Read More', $product);
        $this->assertMatchesRegularExpression('/class="yc-grocery-button"\s+data-yc-part="color-primary">Add to Basket</', $product);
        $this->assertStringNotContainsString('ADD TO BAG', $product);

        $cart = $this->phoneView($html, 'cart');
        // The Grocery header bar on the app-bar colour above the basket (GroceryHeader), search and no heart.
        $this->assertLessThan(strpos($cart, 'Basket (2)'), strpos($cart, 'yc-brand-grocery-bar'));
        $this->assertMatchesRegularExpression('/class="yc-brand-grocery-bar"\s+data-yc-part="color-primary">\s*<span class="yc-brand-search yc-brand-search-grocery">.*?Search groceries, bakery….*?<\/div>/s', $cart);
        $this->assertDoesNotMatchRegularExpression('/yc-brand-grocery-bar.*?yc-brand-heart.*?Basket \(2\)/s', $cart);
        // The stepper shows a bin at quantity 1, as QuantityStepper does.
        $this->assertSame(2, substr_count($cart, 'class="yc-grocery-bin"'));
        $this->assertStringNotContainsString('<span>−</span>', $cart);
        $this->assertStringContainsString('Basket (2)', $cart);
        $this->assertStringContainsString('Coupon Code', $cart);
        $this->assertStringContainsString('Order Summary', $cart);
        $this->assertStringContainsString('Subtotal', $cart);
        $this->assertStringContainsString('Delivery Fee', $cart);
        $this->assertMatchesRegularExpression('/class="yc-grocery-cta"\s+data-yc-part="color-secondary">.*?Place Order.*?AED 21\.25/s', $cart, 'Place Order with the total, in the secondary colour');
        $this->assertStringNotContainsString('PROCEED TO CHECKOUT', $cart);

        // Tab bar: Home, Categories, Basket, Wishlist, More; Basket selected in the basket.
        preg_match_all('/data-tab="(\w+)"[^>]*>.*?<span>([^<]+)<\/span>/s', $cart, $tabs);
        $this->assertSame(['Home', 'Categories', 'Basket', 'Wishlist', 'More'], $tabs[2]);
        $this->assertStringContainsString('yc-brand-tabbar yc-brand-tabbar-grocery', $cart);
        $this->assertStringContainsString('Delivery in 30 minutes', $cart, 'the delivery line under the basket header');
        $this->assertMatchesRegularExpression('/yc-brand-tab yc-brand-tab-on" data-tab="bag"/', $cart);
        $this->assertMatchesRegularExpression('/yc-brand-tab yc-brand-tab-on" data-tab="home"/', $this->phoneView($html, 'home'));
    }

    public function test_grocery_words_are_in_arabic_for_an_arabic_first_client(): void
    {
        $this->tenant->forceFill([
            'theme_id' => Theme::where('key', 'grocery')->value('id'), 'commerce_platform' => 'shopify', 'shopify_shop_domain' => null,
            'languages' => [['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'ar',
        ])->save();
        $this->signIn();
        $html = $this->get('/admin/branding')->getContent();

        $this->assertStringContainsString('أضف إلى السلة', $this->phoneView($html, 'product'));
        $this->assertStringContainsString('السلة (2)', $this->phoneView($html, 'cart'));
        $this->assertStringContainsString('إتمام الطلب', $this->phoneView($html, 'cart'));
        $this->assertStringContainsString('قائمة الأمنيات', $this->phoneView($html, 'cart'), 'Wishlist tab');
    }

    public function test_a_short_description_has_no_read_more(): void
    {
        $this->tenant->forceFill(['theme_id' => Theme::where('key', 'grocery')->value('id')])->save();
        $this->store->products['fake-product-1'] = new Product(id: 'fake-product-1', title: 'Linen Shirt', slug: 'linen-shirt', description: 'Soft linen.', minPrice: new Money(14900, 'AED'), maxPrice: new Money(14900, 'AED'));
        $this->store->products['fake-product-2'] = new Product(id: 'fake-product-2', title: 'Silk Scarf', slug: 'silk-scarf', minPrice: new Money(8950, 'AED'), maxPrice: new Money(8950, 'AED'));
        $this->signIn();

        $product = $this->phoneView($this->get('/admin/branding')->getContent(), 'product');

        $this->assertStringContainsString('Soft linen.', $product, 'the store\'s own description');
        $this->assertStringNotContainsString('Read More', $product);
    }

    public function test_every_top_level_category_is_a_tab(): void
    {
        $this->store->categories = array_map(fn (int $i) => new Category("cat-{$i}", "Category {$i}", "col-{$i}"), range(1, 7));
        $this->signIn();

        $home = $this->phoneView($this->get('/admin/branding')->getContent(), 'home');

        $this->assertSame(7, preg_match_all('/class="yc-brand-category-tab[ "]/', $home), 'all seven, as the app splits one row between them');
    }

    public function test_the_icon_view_uses_the_uploaded_icon_and_splash(): void
    {
        $this->appAssets($this->tenant);
        $this->tenant->forceFill(['app_splash_color' => '#0F1626'])->save();
        $this->signIn();

        foreach ([$this->get('/admin/branding')->getContent(), $this->get(BrandingController::signedShowUrl($this->tenant))->getContent()] as $html) {
            $icon = $this->phoneView($html, 'icon');

            $this->assertMatchesRegularExpression('#data-yc-brand="icon" src="[^"]*app-assets/'.$this->tenant->id.'/icon\.png"#', $icon);
            $this->assertMatchesRegularExpression('#data-yc-brand="icon-empty"[^>]*hidden#', $icon, 'no letter in place of the icon');
            $this->assertMatchesRegularExpression('#data-yc-brand="splash" src="[^"]*app-assets/'.$this->tenant->id.'/splash\.png"#', $icon);
            $this->assertMatchesRegularExpression('/data-yc-brand="splash-screen" data-yc-part="splash"\s*>/', $icon, 'splash screen ready, not hidden');
            $this->assertMatchesRegularExpression('/data-yc-brand-splash-toggle aria-pressed="false"\s*>Splash screen/', $html, 'the toggle is there');
            $this->assertStringContainsString('--yc-brand-splash: #0F1626', $html);
        }
    }

    public function test_without_an_icon_the_first_letter_shows_in_the_brand_colour(): void
    {
        $this->signIn();
        $icon = $this->phoneView($this->get('/admin/branding')->getContent(), 'icon');

        $this->assertMatchesRegularExpression('/data-yc-brand="icon" src="" alt=""\s+hidden/', $icon);
        $this->assertMatchesRegularExpression('/data-yc-brand="icon-empty"\s*>A</', $icon);
    }

    // ---------- Cost: capped, flat however big the store ----------

    public function test_queries_and_products_do_not_grow_with_the_store(): void
    {
        $this->signIn();
        $this->get('/admin/branding')->assertOk();

        $count = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $html = $this->get('/admin/branding')->assertOk()->getContent();
            DB::disableQueryLog();

            return [count(DB::getQueryLog()), substr_count($this->phoneView($html, 'product').$this->phoneView($html, 'cart'), 'yc-app-price')];
        };

        [$small, $drawnSmall] = $count();

        for ($i = 4; $i <= 60; $i++) {
            $this->store->products["extra-{$i}"] = new Product(id: "extra-{$i}", title: "Extra {$i}", slug: "extra-{$i}", minPrice: new Money(1000, 'AED'), maxPrice: new Money(1000, 'AED'));
        }
        cache()->flush();

        [$large, $drawnLarge] = $count();

        $this->assertSame($small, $large, 'same queries for 3 or 60 products');
        $this->assertSame($drawnSmall, $drawnLarge);
        $this->assertLessThanOrEqual(BrandingPreview::PRODUCTS, $drawnLarge, 'one product page and two bag lines at most');
    }

    // ---------- Script: switch, keyboard, re-renders, hover ----------

    public function test_the_script_keeps_the_view_across_re_renders_and_works_from_the_keyboard(): void
    {
        $js = (string) file_get_contents(public_path('js/branding-preview.js'));

        foreach ([
            "root.setAttribute('data-yc-brand-view', view)", // on <html>, outside Livewire
            "root.setAttribute('data-yc-brand-splash'",
            'new MutationObserver',                         // re-sync the buttons after a re-render
            "case 'ArrowRight'", "case 'ArrowLeft'", "case 'Home'", "case 'End'",
            "button.setAttribute('aria-checked'",
            "button.setAttribute('tabindex'",
            "'[data-yc-brand-input]'",
        ] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }

        $css = (string) file_get_contents(public_path('css/phone-frame.css'));
        $this->assertStringContainsString('html[data-yc-brand-view="cart"] .yc-brand-cart', $css);
        $this->assertStringContainsString('html:not([data-yc-brand-view]) .yc-brand-home', $css, 'Home without the script');

        $layout = (string) file_get_contents(public_path('js/editor-layout.js'));
        $this->assertStringContainsString("addEventListener('mouseover'", $layout, 'hovering a colour field outlines where it is used');
        $this->assertStringContainsString('[data-yc-hover][data-yc-part]', $layout);

        $this->signIn();
        $this->get('/admin')->assertSee('js/branding-preview.js', false);
    }

    // ---------- Access ----------

    public function test_staff_are_sent_to_clients(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin/branding')->assertRedirect('/admin/clients');
    }

    // ---------- Helpers ----------

    private function assertOneLayoutAndPhone(string $html): void
    {
        $this->assertSame(1, preg_match_all('/data-yc-editor(?![-\w])/', $html), 'one editor layout');
        $this->assertSame(1, substr_count($html, 'data-yc-editor-preview'), 'one preview column');
        $column = substr($html, strpos($html, 'data-yc-editor-preview'));
        $this->assertSame(1, substr_count(substr($column, 0, strpos($column, 'data-yc-brand-switch')), 'class="yc-phone-box"'), 'one phone, then the switch under it');
        $this->assertLessThan(strpos($html, 'data-yc-editor-preview'), strpos($html, 'class="yc-editor-form"'));
    }

    /** @param  list<string>  $keys */
    private function assertPhoneKeys(array $keys): void
    {
        foreach (['app-name', 'logo', 'color-primary', 'color-secondary', 'app-icon', 'splash'] as $key) {
            $this->assertContains($key, $keys, "the phone has a part for {$key}");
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

    /** One view's markup, from its opening tag to the next view (or the switch). */
    private function phoneView(string $html, string $name): string
    {
        $start = strpos($html, 'data-yc-brand-view="'.$name.'"');
        $this->assertNotFalse($start, $name);
        $ends = array_filter([strpos($html, 'data-yc-brand-view="', $start + 20), strpos($html, 'data-yc-brand-switch', $start)]);

        return substr($html, $start, min($ends) - $start);
    }

    /** The phone screen's markup, without Livewire's own attributes. */
    private function phoneMarkup(string $html): string
    {
        $start = strpos($html, 'class="yc-phone-box"', strpos($html, 'data-yc-editor-preview'));
        $end = strpos($html, 'data-yc-brand-switch');

        return preg_replace(['/<!--\[if (BLOCK|ENDBLOCK)\]><!\[endif\]-->/', '/\s+wire:[\w.-]+="[^"]*"/', '/\s+/'], ['', '', ' '], substr($html, $start, $end - $start));
    }

    public function test_category_tabs_use_the_themes_label_weight_like_the_app(): void
    {
        // QA 8.9 (from M8.1): main_category_selector.dart draws the tabs in labelLarge: body size, label weight (bold in Grocery).
        $css = (string) file_get_contents(public_path('css/phone-frame.css'));

        $this->assertMatchesRegularExpression('/\.yc-brand-category-tab \{[^}]*font-size: var\(--yc-app-body-size, 14px\);[^}]*font-weight: var\(--yc-app-label-weight, 500\);/s', $css);
    }
}
