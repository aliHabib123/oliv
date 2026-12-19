<?php

namespace App\Services\Branding;

use App\Enums\ShopifyConnectionState;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\Data\Money;
use App\Services\Home\CatalogLookup;
use App\Services\Home\HomePreview;
use App\Services\Home\HomeStoreHealth;
use App\Services\Home\ThemeBranding;

/**
 * Card 8.6: what the Branding phone draws, on the sign-up Branding step and on the Branding page
 * (one drawing, resources/views/components/branding-preview.blade.php). Four views:
 *
 *  - Home: the client's own Home (from their template), with the app bar carrying their logo and name;
 *  - Product and Cart: a product page and a bag, from the client's newest products when the store can
 *    be read, otherwise sample products (never more than PRODUCTS, however big the store);
 *  - App icon: the icon on a phone's home screen with the app name under it, and the splash screen.
 *
 * Everything is drawn from the values the form holds (not what is saved), in the client's theme
 * with those brand colours over it. Each colour role (buttons, prices, selected tab) carries the
 * linked-editing key of the brand colour it follows (card 8.5), so hovering a colour field shows
 * where that colour is used.
 */
class BrandingPreview
{
    /** The views under the phone, in order. */
    public const VIEWS = ['home' => 'Home', 'product' => 'Product', 'cart' => 'Cart', 'icon' => 'App icon'];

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

    /** Sample products per industry (theme key), when the store can't be read yet. Prices in minor units. */
    private const SAMPLES = [
        'fashion' => [
            ['title' => 'Linen wrap dress', 'brand' => 'Sample product', 'amount' => 32000, 'compare' => 40000, 'option' => 'Size', 'values' => ['S', 'M', 'L']],
            ['title' => 'Everyday tote', 'brand' => 'Sample product', 'amount' => 18500, 'compare' => null, 'option' => 'Colour', 'values' => ['Sand', 'Black']],
            ['title' => 'Leather sandals', 'brand' => 'Sample product', 'amount' => 24000, 'compare' => null, 'option' => 'Size', 'values' => ['38', '39', '40']],
        ],
        'grocery' => [
            ['title' => 'Fresh strawberries 250 g', 'brand' => 'Sample product', 'amount' => 1450, 'compare' => 1800, 'option' => 'Pack', 'values' => ['250 g', '500 g']],
            ['title' => 'Whole milk 1 L', 'brand' => 'Sample product', 'amount' => 675, 'compare' => null, 'option' => 'Size', 'values' => ['1 L', '2 L']],
            ['title' => 'Sourdough loaf', 'brand' => 'Sample product', 'amount' => 1200, 'compare' => null, 'option' => 'Slices', 'values' => ['Whole', 'Sliced']],
        ],
    ];

    private const SAMPLE_CURRENCY = 'AED';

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

        [$products, $sample] = $this->products($tenant, $home['locale'], $theme?->key);
        $currency = $products[0]['currency'] ?? self::SAMPLE_CURRENCY;
        $bag = array_slice($products, 0, 2);
        $total = array_sum(array_map(fn (array $product): int => (int) ($product['amount'] ?? 0), $bag));

        return [
            'screen' => $home,
            'live' => [
                'primary' => self::followers($home['style'], $brand['primary_color'] ?? null, 'primary'),
                'secondary' => self::followers($home['style'], $brand['secondary_color'] ?? null, 'secondary'),
            ],
            'parts' => self::colorParts($theme),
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
            'total' => $total > 0 ? $currency.' '.(new Money($total, $currency))->toDecimal() : null,
        ];
    }

    /**
     * Which brand colour each colour role follows in the client's theme, as a linked-editing key
     * (null: the role uses a colour the client doesn't set, e.g. the text colour). Same rules as
     * ThemeBranding::apply(): primary drives primary (and the app bar), secondary drives secondary and
     * the accent when the theme ties the accent to its secondary colour.
     *
     * @return array{primary: string, button: ?string, price: ?string, selected_tab: ?string, accent: ?string}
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
            'button' => $follows($roles['button'] ?? 'primary'),
            'price' => $follows($roles['price'] ?? null),
            'selected_tab' => $follows($roles['selected_tab'] ?? 'primary'),
            'accent' => $follows('accent'),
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
     * The client's newest products (one cached store read, at most PRODUCTS), or samples for their industry.
     *
     * @return array{0: list<array<string, mixed>>, 1: bool} products, and whether they are samples
     */
    private function products(Tenant $tenant, string $locale, ?string $industry): array
    {
        $real = $this->canReadStore($tenant)
            ? CatalogLookup::for($tenant)->railProducts(['type' => 'newest'], self::PRODUCTS, $locale)
            : null;

        if (is_array($real) && $real !== []) {
            return [array_map(fn (array $product): array => $product + ['option' => null, 'values' => []], array_slice($real, 0, self::PRODUCTS)), false];
        }

        $samples = self::SAMPLES[$industry] ?? self::SAMPLES['fashion'];

        return [array_map(fn (array $sample): array => [
            'title' => $sample['title'],
            'brand' => $sample['brand'],
            'price' => self::SAMPLE_CURRENCY.' '.(new Money($sample['amount'], self::SAMPLE_CURRENCY))->toDecimal(),
            'compare_at' => $sample['compare'] ? self::SAMPLE_CURRENCY.' '.(new Money($sample['compare'], self::SAMPLE_CURRENCY))->toDecimal() : null,
            'image' => null,
            'amount' => $sample['amount'],
            'currency' => self::SAMPLE_CURRENCY,
            'option' => $sample['option'],
            'values' => $sample['values'],
        ], $samples), true];
    }

    /** A Shopify store must be connected before it is read; other platforms are read as they are. */
    private function canReadStore(Tenant $tenant): bool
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
