<?php

namespace App\Services\Branding;

use App\Enums\HomeLayoutMode;
use App\Enums\ShopifyConnectionState;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Commerce\Data\Money;
use App\Services\Home\CatalogLookup;
use App\Services\Home\HomePreview;
use App\Services\Home\HomeStoreHealth;
use App\Services\Home\ThemeBranding;
use App\Support\LocalizedText;
use Illuminate\Support\Carbon;

/**
 * Card 8.6: what the Branding phone draws, on the sign-up Branding step and on the Branding page
 * (one drawing, resources/views/components/branding-preview.blade.php). Five views, each drawn as the app
 * draws it (rule since card 6.14):
 *
 *  - Home: the app's Home header (Fashion: greeting, wishlist heart and search; Grocery: the app-bar coloured
 *    search bar and the delivery line), with every top-level category as a tab when the client has a Home
 *    screen per top-level category (card 8.7), over the client's own Home;
 *  - Product and Cart: the theme's product page and bag (Fashion, or Grocery's own), from the client's newest
 *    products when the store can be read, otherwise sample products in the client's currency (never more
 *    than PRODUCTS, however big the store);
 *  - Sign in: the app's Log In / Register screen, which shows the logo at the top in its own colours (the
 *    More tab's app bar and the first-launch intro show it too);
 *  - App icon: the icon on a phone's home screen with the app name under it, and the splash screen.
 *
 * The app's own words are in the client's default language where the app has them (lang/<code>/storefront.php,
 * screens.*), right to left for Arabic.
 *
 * Everything is drawn from the values the form holds (not what is saved), in the client's theme
 * with those brand colours over it. Each colour role (buttons, prices, selected tab) carries the
 * linked-editing key of the brand colour it follows (card 8.5), so hovering a colour field shows
 * where that colour is used.
 */
class BrandingPreview
{
    /** The views under the phone, in order. */
    public const VIEWS = ['home' => 'Home', 'product' => 'Product', 'cart' => 'Cart', 'sign-in' => 'Sign in', 'icon' => 'App icon'];

    /** Category tabs while the store can't be read, per industry (theme key) and language. */
    private const SAMPLE_TABS = [
        'fashion' => [
            'en' => ['Women', 'Men', 'Kids'],
            'ar' => ['نساء', 'رجال', 'أطفال'],
        ],
        'grocery' => [
            'en' => ['Fruit & veg', 'Dairy', 'Bakery'],
            'ar' => ['فواكه وخضار', 'ألبان', 'مخبوزات'],
        ],
    ];

    /** Products read for the Product and Cart views: the first is the product page, two go in the bag. */
    public const PRODUCTS = 3;

    /** Home sections drawn; only the top of Home shows on the phone. */
    public const MAX_SECTIONS = 20;

    /** Linked-editing keys (data-yc-part) shared by the form fields and the phone. */
    public const PART_APP_NAME = 'app-name';

    public const PART_LOGO = 'logo';

    public const PART_PRIMARY = 'color-primary';

    public const PART_SECONDARY = 'color-secondary';

    public const PART_ICON = 'app-icon';

    public const PART_SPLASH = 'splash';

    /** Sample products per industry (theme key), when the store can't be read yet. Prices in the client's currency. */
    private const SAMPLES = [
        'fashion' => [
            ['title' => 'Linen wrap dress', 'description' => 'A relaxed wrap dress in washed linen, with a tie waist and short sleeves.', 'brand' => 'Sample product', 'price' => '320', 'compare' => '400', 'option' => 'Size', 'values' => ['S', 'M', 'L']],
            ['title' => 'Everyday tote', 'description' => 'A roomy canvas tote with leather handles and an inside pocket.', 'brand' => 'Sample product', 'price' => '185', 'compare' => null, 'option' => 'Colour', 'values' => ['Sand', 'Black']],
            ['title' => 'Leather sandals', 'description' => 'Flat leather sandals with a cushioned footbed.', 'brand' => 'Sample product', 'price' => '240', 'compare' => null, 'option' => 'Size', 'values' => ['38', '39', '40']],
        ],
        'grocery' => [
            ['title' => 'Fresh strawberries 250 g', 'description' => 'Sweet, juicy strawberries picked at their best and packed the same day. Rinse just before eating and keep them in the fridge for up to three days.', 'brand' => 'Sample product', 'price' => '14.50', 'compare' => '18', 'option' => 'Pack', 'values' => ['250 g', '500 g']],
            ['title' => 'Whole milk 1 L', 'description' => 'Fresh whole milk from local farms.', 'brand' => 'Sample product', 'price' => '6.75', 'compare' => null, 'option' => 'Size', 'values' => ['1 L', '2 L']],
            ['title' => 'Sourdough loaf', 'description' => 'Slow-fermented sourdough with a crisp crust, baked every morning.', 'brand' => 'Sample product', 'price' => '12', 'compare' => null, 'option' => 'Slices', 'values' => ['Whole', 'Sliced']],
        ],
    ];

    /** Only when neither the store nor the client's settings name a currency. */
    private const FALLBACK_CURRENCY = 'AED';

    /** The app's words drawn around the content (lang/<code>/storefront.php, screens.*). */
    private const WORDS = [
        'greeting_prefix', 'greeting_morning', 'greeting_afternoon', 'greeting_evening', 'search', 'grocery_search',
        'tab_home', 'tab_categories', 'tab_favorites', 'tab_bag', 'tab_more', 'including_vat', 'off', 'available_options',
        'add_to_bag', 'product_description', 'your_bag', 'qty', 'grand_total', 'vat_inclusive', 'proceed_to_checkout',
        'log_in_register', 'welcome', 'log_in_to_continue', 'log_in', 'register', 'email_address', 'password',
        'log_in_button', 'forgot_password', 'tab_basket', 'tab_wishlist', 'add_to_basket', 'grocery_percent_off',
        'read_more', 'basket_title', 'coupon_code', 'enter_code', 'apply_code', 'order_summary', 'subtotal',
        'delivery_fee', 'delivery_at_checkout', 'place_order', 'shop_by_category', 'shop',
    ];

    public function __construct(private HomePreview $home) {}

    /**
     * @param  array{app_name?: ?string, logo?: ?string, primary_color?: ?string, secondary_color?: ?string, icon?: ?string, splash?: ?string, splash_color?: ?string}  $values
     *                                                                                                                                                                           what the form holds; images as URLs the browser can load
     * @return array<string, mixed>
     */
    public function build(Tenant $tenant, array $values): array
    {
        $brand = ThemeBranding::fromBasic($values);
        $theme = $tenant->theme ?? Theme::default();

        $home = $this->home->build($tenant, $this->homeSections($tenant), brand: $brand);
        // Sections shoppers wouldn't see (hidden, out of schedule, nothing to show) are left out, as in the app.
        $sections = array_values(array_filter($home['sections'], fn (array $section): bool => $section['state'] === null));
        unset($home['sections']);

        $locale = $home['locale'];
        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config') ?? [];
        $readable = self::canReadStore($tenant);
        $lookup = $readable ? CatalogLookup::for($tenant) : null;

        $real = $lookup?->railProducts(['type' => 'newest'], self::PRODUCTS, $locale);
        $currency = $real[0]['currency'] ?? null;
        $currency ??= self::checkoutCurrency($config);
        $currency ??= $lookup?->currency() ?? self::FALLBACK_CURRENCY;

        [$products, $sample] = is_array($real) && $real !== []
            ? [array_slice($real, 0, self::PRODUCTS), false]
            : [self::samples($theme?->key, $currency), true];

        $bag = array_slice($products, 0, 2);
        $total = array_sum(array_map(fn (array $product): int => (int) ($product['amount'] ?? 0), $bag));

        // Card 8.7: tabs at the top only for a Home screen per top-level category: every top-level
        // category, as the app splits one row between them all (main_category_selector.dart).
        $layout = HomeLayoutMode::for($tenant, $theme);
        $tabs = $layout === HomeLayoutMode::PerCategory
            ? array_map(fn (string $title): array => ['id' => null, 'title' => $title], $lookup?->topCategories($locale) ?? self::sampleTabs($theme, $locale))
            : [];

        return [
            'screen' => $home,
            ...self::homeHeader($tenant, $theme, $locale, is_array($config) ? $config : [], $tabs, $layout),
            'live' => [
                'primary' => self::followers($home['style'], $brand['primary_color'] ?? null, 'primary'),
                'secondary' => self::followers($home['style'], $brand['secondary_color'] ?? null, 'secondary'),
            ],
            'sections' => $sections,
            'app_name' => filled($values['app_name'] ?? null) ? trim((string) $values['app_name']) : null,
            'logo' => self::url($values['logo'] ?? null),
            'icon' => self::url($values['icon'] ?? null),
            'splash' => self::url($values['splash'] ?? null),
            'splash_color' => $splash = ThemeBranding::normalize($values['splash_color'] ?? null) ?? ThemeBranding::WHITE,
            'splash_on' => ThemeBranding::onColor($splash),
            'products' => $products,
            'sample' => $sample,
            'bag' => $bag,
            'off' => self::percentOff($products[0] ?? null),
            'total' => $total > 0 ? $currency.' '.(new Money($total, $currency))->toDecimal() : null,
        ];
    }

    /**
     * Card 8.7: the app's Home header as both phones draw it (Branding, and Top-level categories):
     * Fashion's greeting, heart and search (home_app_bar.dart) or Grocery's search bar and delivery line
     * (grocery_home_header.dart), then the top-level categories as tabs. The tabs are drawn always and
     * shown only for a Home screen per top-level category, so the sign-up step can show or hide them
     * as the client answers (resources/views/components/branding-preview/home-header.blade.php).
     *
     * @param  list<array{id: ?string, title: string}>  $tabs  in the app's order
     * @return array{words: array<string, string>, header: string, grocery: bool, greeting: string, tabs: list<array{id: ?string, title: string}>, show_tabs: bool, eta: ?string, parts: array<string, ?string>}
     */
    public static function homeHeader(Tenant $tenant, ?Theme $theme, string $locale, array $config, array $tabs, HomeLayoutMode $layout): array
    {
        return [
            'words' => self::words($locale),
            // Grocery draws its own Home header, product page, basket and tab bar (lib/Themes/grocery).
            'header' => $theme?->key === 'grocery' ? 'grocery' : 'fashion',
            'grocery' => $theme?->key === 'grocery',
            'greeting' => self::greeting($tenant),
            'tabs' => $tabs,
            'show_tabs' => $layout === HomeLayoutMode::PerCategory,
            // Saved per language on Store details (a plain string before card 3.18); the preview language first.
            'eta' => LocalizedText::pick($config['store']['delivery_eta_text'] ?? null, $locale, $tenant->defaultLanguage()),
            'parts' => self::colorParts($theme),
        ];
    }

    /**
     * Top-level categories to draw while the store can't be read, for the client's industry and language.
     *
     * @return list<string>
     */
    public static function sampleTabs(?Theme $theme, string $locale): array
    {
        $industry = self::SAMPLE_TABS[$theme?->key] ?? self::SAMPLE_TABS['fashion'];

        return $industry[$locale] ?? $industry['en'];
    }

    /**
     * Which brand colour each colour role follows in the client's theme, as a linked-editing key
     * (null: the role uses a colour the client doesn't set, e.g. the text colour). Same rules as
     * ThemeBranding::apply(): primary drives primary (and the app bar), secondary drives secondary and
     * the accent when the theme ties the accent to its secondary colour.
     *
     * @return array{primary: string, app_bar: ?string, button: ?string, price: ?string, selected_tab: ?string, accent: ?string, secondary: string}
     */
    public static function colorParts(?Theme $theme): array
    {
        $tokens = $theme?->toContract()['tokens'] ?? [];
        $colors = is_array($tokens['colors'] ?? null) ? $tokens['colors'] : [];
        $roles = is_array($tokens['color_roles'] ?? null) ? $tokens['color_roles'] : [];

        $follows = fn (?string $key): ?string => match (true) {
            $key === 'primary' => self::PART_PRIMARY,
            $key === 'secondary' => self::PART_SECONDARY,
            $key === 'accent' && ThemeBranding::normalize($colors['accent'] ?? null) !== null
                && ThemeBranding::normalize($colors['accent'] ?? null) === ThemeBranding::normalize($colors['secondary'] ?? null) => self::PART_SECONDARY,
            default => null,
        };

        // Without a role the drawing falls back to primary for buttons and the selected tab, the text colour for prices.
        return [
            // Drawn in the primary colour itself: the app bar, banners, the quick-add button.
            'primary' => self::PART_PRIMARY,
            // The app bar (Grocery's Home header) follows primary only when the theme ties it to primary.
            'app_bar' => ThemeBranding::normalize($colors['app_bar'] ?? null) === null
                || ThemeBranding::normalize($colors['app_bar'] ?? null) === ThemeBranding::normalize($colors['primary'] ?? null) ? self::PART_PRIMARY : null,
            'button' => $follows($roles['button'] ?? 'primary'),
            'price' => $follows($roles['price'] ?? null),
            'selected_tab' => $follows($roles['selected_tab'] ?? 'primary'),
            'accent' => $follows('accent'),
            // Grocery's Place Order bar is drawn in the secondary colour itself.
            'secondary' => self::PART_SECONDARY,
        ];
    }

    /**
     * The theme variables that currently hold a brand colour (variable => its on-colour variable, if any),
     * so the sign-up page can move them as the colour is picked, before anything is saved.
     *
     * @return array<string, ?string>
     */
    public static function followers(string $style, ?string $color, string $name): array
    {
        if ($color === null) {
            return [];
        }

        $follow = [];

        foreach (explode('; ', $style) as $declaration) {
            [$variable, $value] = array_pad(explode(': ', $declaration, 2), 2, null);

            if ($value === null || strcasecmp($value, $color) !== 0) {
                continue;
            }

            $follow[$variable] = match (true) {
                $variable === "--yc-app-{$name}" => "--yc-app-on-{$name}",
                $name === 'primary' && $variable === '--yc-app-app-bar' => '--yc-app-on-app-bar',
                str_starts_with($variable, '--yc-app-role-') => '--yc-app-on-role-'.substr($variable, 14),
                default => null,
            };
        }

        return $follow;
    }

    /**
     * The client's Home as shoppers see it (the published default tab), its draft before the first
     * publish. Template choice fills it (card 6.13), so the Branding step after it always has one.
     *
     * @return list<array<string, mixed>>
     */
    private function homeSections(Tenant $tenant): array
    {
        $tab = HomeTab::where('tenant_id', $tenant->id)->default()->first();
        $sections = $tab?->sections ?: ($tab?->draft_sections ?: []);

        return array_slice(array_values(array_filter((array) $sections, 'is_array')), 0, self::MAX_SECTIONS);
    }

    /**
     * Card 8.9: sample products for a client whose store can't be read, in their industry and their checkout
     * currency (AED when none is set); the landing page phone uses them too.
     *
     * @return list<array<string, mixed>>
     */
    public static function samplesFor(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config');

        return self::samples(($tenant->theme ?? Theme::default())?->key, self::checkoutCurrency(is_array($config) ? $config : []) ?? self::FALLBACK_CURRENCY);
    }

    /** The client's checkout currency from their settings, when it's a currency code. */
    private static function checkoutCurrency(array $config): ?string
    {
        $currency = $config['checkout']['currency'] ?? null;

        return is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) ? $currency : null;
    }

    /**
     * The industry's sample products, priced in the client's currency.
     *
     * @return list<array<string, mixed>>
     */
    private static function samples(?string $industry, string $currency): array
    {
        $money = fn (string $amount): Money => Money::fromDecimal($amount, $currency);

        return array_map(fn (array $sample): array => self::withOff([
            'title' => $sample['title'],
            'brand' => $sample['brand'],
            'price' => $currency.' '.$money($sample['price'])->toDecimal(),
            'compare_at' => $sample['compare'] ? $currency.' '.$money($sample['compare'])->toDecimal() : null,
            'image' => null,
            'amount' => $money($sample['price'])->amount,
            'compare_amount' => $sample['compare'] ? $money($sample['compare'])->amount : null,
            'currency' => $currency,
            'option' => $sample['option'],
            'values' => $sample['values'],
            'description' => $sample['description'],
            // Grocery's card line: the first pack size, as the app reads a size option.
            'unit' => $industry === 'grocery' ? ($sample['values'][0] ?? null) : null,
        ]), self::SAMPLES[$industry] ?? self::SAMPLES['fashion']);
    }

    /**
     * The app's words in the preview language; English where the app has no translation.
     *
     * @return array<string, string>
     */
    public static function words(string $locale): array
    {
        $words = [];

        foreach (self::WORDS as $word) {
            $key = "storefront.screens.{$word}";
            $words[$word] = ClientLanguages::translation($key, $locale) ?? (string) __($key, [], 'en');
        }

        return $words;
    }

    /** The Home greeting's time of day, as the app picks it (5–12 morning, 12–18 afternoon), in the client's time zone. */
    private static function greeting(Tenant $tenant): string
    {
        $hour = Carbon::now($tenant->timezoneName())->hour;

        return match (true) {
            $hour >= 5 && $hour < 12 => 'greeting_morning',
            $hour >= 12 && $hour < 18 => 'greeting_afternoon',
            default => 'greeting_evening',
        };
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private static function withOff(array $product): array
    {
        return [...$product, 'off' => self::percentOff($product)];
    }

    /** The product's discount in whole percent ("20% OFF" on the product page, "20% off" on the cards), when it is on sale. */
    public static function percentOff(?array $product): ?int
    {
        $price = $product['amount'] ?? null;
        $compare = $product['compare_amount'] ?? null;

        return is_int($price) && is_int($compare) && $compare > $price ? (int) round(($compare - $price) * 100 / $compare) : null;
    }

    /** Whether the client's store can be read now (connected and not marked down); shared with the landing page phone. */
    public static function canReadStore(Tenant $tenant): bool
    {
        if (HomeStoreHealth::isDown($tenant->id)) {
            return false;
        }

        return $tenant->commercePlatform() !== 'shopify'
            || $tenant->shopifyConnectionState() === ShopifyConnectionState::Connected;
    }

    /** Only http(s) addresses or paths on this site reach the drawing. */
    private static function url(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^(https?://|/)#i', trim($url)) ? trim($url) : null;
    }
}
