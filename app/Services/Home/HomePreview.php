<?php

namespace App\Services\Home;

use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Support\ClientTime;
use App\Support\LocalizedText;
use App\Support\StoredImage;
use Illuminate\Support\Carbon;

/**
 * Data for the Home screen editor's phone preview: a tab's sections (the draft, as the
 * editor holds it) ready to draw in one of the client's languages, styled by the client's theme tokens.
 *
 * Unlike /v1/home nothing is left out: hidden sections, sections outside their schedule and
 * grids with nothing to show are kept, with a note, so the client sees the whole tab.
 * Product rows show real products from the store (cached like /v1/catalog) and fall back
 * to placeholders when the store can't be read.
 */
class HomePreview
{
    /** Cards drawn per product row. */
    private const RAIL_CARDS = 6;

    /** Product rows read from the store per preview; later rows show placeholders. */
    public const MAX_RAIL_READS = 10;

    private int $railReads = 0;

    /** The client's time zone, for the schedule notes. */
    private string $timezone = Tenant::DEFAULT_TIMEZONE;

    /** Fallback ratios when the theme has none for a name. */
    private const RATIO_FALLBACKS = [
        'hero' => '4:5', 'banner' => '16:9', 'banner_half' => '3:4', 'tile' => '3:4', 'logo' => '1:1',
        'product' => '3:4', 'banner_strip' => '11:3', 'banner_third' => '6:5', 'tile_wide' => '7:5', 'tile_portrait' => '14:15',
        'welcome' => '3:4',
    ];

    /** banner_grid: ratio name by the number of banners in a row (as in the editor). */
    private const BANNER_GRID_RATIOS = [1 => 'banner_strip', 2 => 'banner_half', 3 => 'banner_third'];

    public function __construct(private GridSourceResolver $grids) {}

    /**
     * @param  list<array<string, mixed>>  $sections  section envelopes (contracts/sections/v1)
     * @param  string|null  $locale  one of the client's languages; their default language otherwise
     * @return array{locale: string, dir: string, grocery: bool, style: string, font_url: ?string, words: array<string, string>, sections: list<array<string, mixed>>}
     */
    public function build(Tenant $tenant, array $sections, ?string $locale = null, ?Carbon $now = null, ?array $brand = null): array
    {
        // $brand: the client's brand colours when the caller already read them (card 8.4: one read for every template preview).
        $screen = $brand === null
            ? $this->screen($tenant, $locale)
            : $this->themeScreen($tenant->theme ?? Theme::default(), self::locale($tenant, $locale), $brand);
        $locale = $screen['locale'];
        $now ??= Carbon::now();
        $this->railReads = 0;
        $this->timezone = $tenant->timezoneName();

        $items = [];

        foreach (array_values($sections) as $section) {
            if (! is_array($section) || ! is_string($section['type'] ?? null)) {
                continue;
            }

            $item = $this->section($section, $tenant, $locale, $now);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return [...$screen, 'sections' => $items];
    }

    /**
     * The phone screen for the client's theme (with its brand colours) in one of the client's languages (their
     * default language when $locale isn't one): direction, theme tokens as CSS custom properties and the theme
     * font. Shared with the Welcome screens preview.
     *
     * @return array{locale: string, dir: string, grocery: bool, style: string, font_url: ?string, words: array<string, string>}
     */
    public function screen(Tenant $tenant, ?string $locale = null): array
    {
        return $this->contractScreen(ThemeBranding::themeFor($tenant), self::locale($tenant, $locale));
    }

    /** $locale when it is one of the client's languages, else the client's default language. */
    public static function locale(Tenant $tenant, ?string $locale): string
    {
        return in_array($locale, ClientLanguages::codesOf($tenant), true) ? $locale : $tenant->defaultLanguage();
    }

    /**
     * The phone screen for a theme (template previews on Branding and the Client form), with a
     * client's brand colours over it when given, as the app draws it.
     *
     * @param  array{primary_color?: string, secondary_color?: string}  $brand  ThemeBranding::brandColors()
     * @return array{locale: string, dir: string, grocery: bool, style: string, font_url: ?string, words: array<string, string>}
     */
    public function themeScreen(?Theme $theme, string $locale = 'en', array $brand = []): array
    {
        $contract = $theme ? ThemeBranding::apply($theme->toContract(), $brand) : null;

        return $this->contractScreen($contract, preg_match(LocalizedText::CODE_PATTERN, $locale) ? $locale : ClientLanguages::fallback());
    }

    /**
     * @param  array<string, mixed>|null  $theme  themes/v1 contract shape
     * @return array{locale: string, dir: string, grocery: bool, style: string, font_url: ?string, words: array<string, string>}
     */
    private function contractScreen(?array $theme, string $locale): array
    {
        $font = $this->fontFamily($theme, $locale);

        return [
            'locale' => $locale,
            'dir' => ClientLanguages::direction($locale),
            // Grocery draws its own buttons, chips and cards (yottocode-app lib/Themes/grocery); the previews follow.
            'grocery' => ($theme['key'] ?? null) === 'grocery',
            'words' => self::words($locale),
            'style' => $this->style($theme, $font),
            'font_url' => $font ? 'https://fonts.bunny.net/css?family='.str_replace(' ', '-', strtolower($font)).':400,500,600,700&display=swap' : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>|null
     */
    private function section(array $section, Tenant $tenant, string $locale, Carbon $now): ?array
    {
        $type = $section['type'];
        $props = is_array($section['props'] ?? null) ? $section['props'] : [];
        $t = fn (mixed $text): ?string => self::text($text, $locale, $tenant->defaultLanguage());

        $choice = fn (string $key, array $allowed, string $default): string => in_array($props[$key] ?? null, $allowed, true) ? $props[$key] : $default;

        $data = match ($type) {
            'announcement_bar' => [
                'messages' => array_values(array_filter(array_map(
                    fn ($message) => is_array($message) ? $t($message['text'] ?? null) : null,
                    self::list($props['messages'] ?? null),
                ))),
            ],
            'hero' => [
                'slides' => array_map(fn (array $slide): array => [
                    'image' => self::picture($slide, $locale),
                    'badge' => $t($slide['badge'] ?? null),
                    'title' => $t($slide['title'] ?? null),
                    'subtitle' => $t($slide['subtitle'] ?? null),
                    'cta' => $t($slide['cta_label'] ?? null),
                ], self::list($props['slides'] ?? null)),
                'style' => $choice('style', ['full', 'peek'], 'full'),
            ],
            'shop_by_category', 'shop_by_brand' => [
                'title' => $t($props['title'] ?? null),
                'items' => array_map(fn (array $item): array => [
                    'title' => $t($item['title'] ?? null),
                    'image' => self::image($item['image'] ?? null),
                ], $this->gridItems($section, $props, $tenant)),
                'layout' => $type === 'shop_by_category' ? $choice('layout', ['carousel', 'grid'], 'carousel') : 'carousel',
                'columns' => in_array($props['columns'] ?? null, [3, 4], true) ? $props['columns'] : 4,
                'view_all' => $type === 'shop_by_category' && ($props['show_view_all'] ?? false) === true,
            ],
            'tile_rail' => [
                'title' => $t($props['title'] ?? null),
                'see_all' => is_array($props['see_all'] ?? null) && filled($props['see_all']['type'] ?? null),
                'label_style' => $choice('label_style', ['none', 'below', 'bar'], 'below'),
                'items' => array_map(fn (array $item): array => [
                    'title' => $t($item['title'] ?? null),
                    'image' => self::picture($item, $locale),
                ], array_slice(self::list($props['items'] ?? null), 0, 20)),
            ],
            'banner_grid' => [
                'title' => $t($props['title'] ?? null),
                'see_all' => is_array($props['see_all'] ?? null) && filled($props['see_all']['type'] ?? null),
                'gap' => $choice('gap', ['none', 'xs', 'sm', 'md'], 'sm'),
                'rows' => array_map(function (array $row) use ($t, $locale): array {
                    $items = array_slice(self::list($row['items'] ?? null), 0, 3);

                    return [
                        'ratio' => str_replace('_', '-', self::BANNER_GRID_RATIOS[max(1, count($items))]),
                        'items' => array_map(fn (array $item): array => [
                            'title' => $t($item['title'] ?? null),
                            'image' => self::picture($item, $locale),
                            'flex' => is_int($item['flex'] ?? null) ? max(1, min(12, $item['flex'])) : 1,
                        ], $items),
                    ];
                }, array_slice(self::list($props['rows'] ?? null), 0, 6)),
            ],
            'product_rail' => [
                'title' => $t($props['title'] ?? null),
                'see_all' => is_array($props['see_all'] ?? null) && filled($props['see_all']['type'] ?? null),
                'layout' => $choice('layout', ['card', 'compact'], 'card'),
                'background' => $choice('background', ['default', 'sale_surface'], 'default'),
                'countdown' => $this->countdown($props['countdown_ends_at'] ?? null, $now),
                ...$this->railProducts($tenant, is_array($props['source'] ?? null) ? $props['source'] : [], (int) ($props['limit'] ?? 10), $locale),
            ],
            'promo_banner' => [
                'image' => self::picture($props, $locale),
                'title' => $t($props['title'] ?? null),
                'text' => $t($props['text'] ?? null),
                'cta' => $t($props['cta_label'] ?? null),
            ],
            'banner_pair' => [
                'items' => array_map(fn (array $item): array => [
                    'image' => self::picture($item, $locale),
                    'title' => $t($item['title'] ?? null),
                ], array_slice(self::list($props['items'] ?? null), 0, 2)),
            ],
            default => null,
        };

        if ($data === null) {
            return null;
        }

        [$state, $note] = $this->state($section, $type, $data, $now, $locale);

        return [
            'id' => is_string($section['id'] ?? null) ? $section['id'] : null,
            'type' => $type,
            'label' => SectionValidator::typeLabel($type),
            'state' => $state,
            'note' => $note,
            'data' => $data,
        ];
    }

    /**
     * Time left on a product row's deal, as the app's timer would show it ("2d 04:15:00"),
     * "Ended" once past, or null without a deal end.
     */
    private function countdown(mixed $endsAt, Carbon $now): ?string
    {
        if (! is_string($endsAt) || $endsAt === '') {
            return null;
        }

        try {
            $end = Carbon::parse($endsAt);
        } catch (\Throwable) {
            return null;
        }

        if ($end->lte($now)) {
            return 'Ended';
        }

        $seconds = (int) $now->diffInSeconds($end, true);
        $days = intdiv($seconds, 86400);
        $clock = sprintf('%02d:%02d:%02d', intdiv($seconds % 86400, 3600), intdiv($seconds % 3600, 60), $seconds % 60);

        return $days > 0 ? "{$days}d {$clock}" : $clock;
    }

    /**
     * Why shoppers wouldn't see a section right now, if they wouldn't.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?string, 1: ?string}
     */
    private function state(array $section, string $type, array $data, Carbon $now, string $locale): array
    {
        if (($section['visible'] ?? true) !== true) {
            return ['hidden', 'Hidden'];
        }

        $schedule = is_array($section['schedule'] ?? null) ? $section['schedule'] : null;

        if ($schedule !== null) {
            try {
                $startsAt = isset($schedule['starts_at']) ? Carbon::parse($schedule['starts_at']) : null;
                $endsAt = isset($schedule['ends_at']) ? Carbon::parse($schedule['ends_at']) : null;
            } catch (\Throwable) {
                return ['scheduled', 'Not shown: the schedule can’t be read'];
            }

            $format = fn (Carbon $at): string => (string) ClientTime::format($at, $this->timezone);

            if ($startsAt !== null && $startsAt->gt($now)) {
                return ['scheduled', 'Scheduled: shows from '.$format($startsAt)];
            }

            if ($endsAt !== null && $endsAt->lte($now)) {
                return ['scheduled', 'Schedule ended '.$format($endsAt)];
            }
        }

        if (in_array($type, GridSourceResolver::GRID_TYPES, true) && $data['items'] === []) {
            return ['empty', 'Not shown: nothing to show yet'];
        }

        return [null, null];
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, mixed>  $props
     * @return list<array<string, mixed>>
     */
    private function gridItems(array $section, array $props, Tenant $tenant): array
    {
        $props['items'] = self::list($props['items'] ?? null);
        $section['props'] = $props;

        return array_values(array_filter($this->grids->items($section, $tenant), 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array{products: list<array<string, mixed>>, placeholder: bool}
     */
    private function railProducts(Tenant $tenant, array $source, int $limit, string $locale): array
    {
        $count = max(1, min($limit, self::RAIL_CARDS));
        $products = null;

        // Shared with /v1/home grids and the editor: after an outage, placeholders for a minute.
        if ($this->railReads < self::MAX_RAIL_READS && ! HomeStoreHealth::isDown($tenant->id)) {
            $this->railReads++;
            // An availability error flags the store as down (CatalogLookup).
            $products = CatalogLookup::for($tenant)->railProducts($source, $count, $locale);
        }

        if ($products === null || $products === []) {
            $products = array_fill(0, $count, ['title' => null, 'brand' => null, 'price' => null, 'compare_at' => null, 'image' => null]);

            return ['products' => $products, 'placeholder' => true];
        }

        return ['products' => $products, 'placeholder' => false];
    }

    /**
     * Theme tokens as CSS custom properties for the phone (only this element carries them).
     */
    private function style(?array $theme, ?string $font): string
    {
        $tokens = $theme['tokens'] ?? [];
        $vars = [];

        foreach (['primary', 'on_primary', 'secondary', 'on_secondary', 'background', 'surface', 'surface_variant', 'on_surface', 'text_primary', 'text_secondary', 'border', 'accent', 'sale', 'sale_surface', 'app_bar', 'on_app_bar'] as $name) {
            $color = $tokens['colors'][$name] ?? null;

            if (is_string($color) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)) {
                $vars['--yc-app-'.str_replace('_', '-', $name)] = $color;
            }
        }

        foreach (['sm', 'md', 'lg'] as $name) {
            $radius = $tokens['radius'][$name] ?? null;

            if (is_int($radius) || is_float($radius)) {
                $vars["--yc-app-radius-{$name}"] = min(64, max(0, $radius)).'px';
            }
        }

        // Card 6.14: spacing steps, the gap between sections, font weights and colour roles, as the app reads them.
        foreach (Theme::SPACING_STEPS as $step) {
            $space = $tokens['spacing'][$step] ?? null;

            if (is_int($space) || is_float($space)) {
                $vars["--yc-app-space-{$step}"] = min(64, max(0, $space)).'px';
            }
        }

        $gap = $tokens['spacing'][$tokens['section_gap'] ?? 'md'] ?? null;

        if (is_int($gap) || is_float($gap)) {
            $vars['--yc-app-section-gap'] = min(64, max(0, $gap)).'px';
        }

        foreach (Theme::FONT_WEIGHT_ROLES as $role) {
            $weight = $tokens['font_weights'][$role] ?? null;

            if (is_int($weight)) {
                $vars["--yc-app-weight-{$role}"] = (string) min(900, max(100, $weight));
            }
        }

        foreach (Theme::COLOR_ROLES as $role) {
            $key = $tokens['color_roles'][$role] ?? null;
            $color = in_array($key, Theme::COLOR_ROLE_KEYS, true) ? ($tokens['colors'][$key] ?? null) : null;

            if (is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                $name = str_replace('_', '-', $role);
                $vars["--yc-app-role-{$name}"] = $color;
                $vars["--yc-app-on-role-{$name}"] = match ($key) {
                    'primary' => $tokens['colors']['on_primary'] ?? self::contrastOn($color),
                    'secondary' => $tokens['colors']['on_secondary'] ?? self::contrastOn($color),
                    default => self::contrastOn($color),
                };
            }
        }

        foreach (['headline', 'title', 'body', 'label', 'caption'] as $name) {
            $size = $tokens['typography']['scale'][$name]['size'] ?? null;
            $weight = $tokens['typography']['scale'][$name]['weight'] ?? null;

            if (is_int($size) || is_float($size)) {
                $vars["--yc-app-{$name}-size"] = min(48, max(8, $size)).'px';
            }

            if (is_int($weight)) {
                $vars["--yc-app-{$name}-weight"] = (string) min(900, max(100, $weight));
            }
        }

        // Card 8.16: the theme's card shadow (Grocery's product cards), as x y blur spread colour.
        $card = $tokens['elevation']['card'] ?? null;

        if (is_array($card) && is_string($card['color'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/', $card['color'])) {
            $length = fn (mixed $value): string => (is_int($value) || is_float($value) ? min(64, max(-64, $value)) : 0).'px';
            $vars['--yc-app-shadow-card'] = implode(' ', [$length($card['x'] ?? 0), $length($card['y'] ?? 0), $length($card['blur'] ?? 0), $length($card['spread'] ?? 0), $card['color']]);
        }

        // Card 8.16: the button text styles (theme v1.1, Grocery 14 and 12). Only the size: the app draws buttons
        // in the button weight (--yc-app-weight-button). Without them the app uses the label size.
        foreach (['button', 'button_small'] as $name) {
            $size = $tokens['typography']['scale'][$name]['size'] ?? null;

            if (is_int($size) || is_float($size)) {
                $vars['--yc-app-'.str_replace('_', '-', $name).'-size'] = min(48, max(8, $size)).'px';
            }
        }

        if (isset($vars['--yc-app-weight-heading'])) {
            $vars['--yc-app-title-weight'] = $vars['--yc-app-weight-heading'];
        }

        if ($font !== null) {
            $vars['--yc-app-font'] = "'{$font}'";
        }

        foreach (array_keys(self::RATIO_FALLBACKS) as $name) {
            $ratio = $theme['image_ratios'][$name] ?? self::RATIO_FALLBACKS[$name];

            if (is_string($ratio) && preg_match('/^(\d{1,3}):(\d{1,3})$/', $ratio, $m) && (int) $m[2] > 0) {
                $vars['--yc-app-ratio-'.str_replace('_', '-', $name)] = "{$m[1]} / {$m[2]}";
            }
        }

        return collect($vars)->map(fn (string $value, string $name) => "{$name}: {$value}")->implode('; ');
    }

    /** White or black, whichever reads better on the colour (the app does the same for roles without an "on" colour). */
    private static function contrastOn(string $hex): string
    {
        [$r, $g, $b] = array_map(function (string $part): float {
            $c = hexdec($part) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));
        $l = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;

        return 1.05 / ($l + 0.05) >= ($l + 0.05) / 0.05 ? '#FFFFFF' : '#000000';
    }

    private function fontFamily(?array $theme, string $locale): ?string
    {
        $family = $theme['tokens']['typography']['font_family'] ?? null;
        $font = is_array($family) ? ($family[$locale] ?? $family[explode('-', $locale)[0]] ?? $family['en'] ?? null) : $family;

        return is_string($font) && preg_match('/^[A-Za-z0-9 ]{1,40}$/', $font) ? $font : null;
    }

    /**
     * The app's own words drawn around the content (lang/{code}/storefront.php), English when the app
     * has no translation in the language.
     *
     * @return array<string, string>
     */
    public static function words(string $locale): array
    {
        $words = [];

        // Card 8.16: the product cards' "% off" (Fashion) and "% Off" (Grocery), Grocery's last category tile.
        foreach (['view_all' => 'home', 'shop' => 'home', 'view_all_categories' => 'home', 'percent_off' => 'screens', 'grocery_percent_off' => 'screens'] as $word => $group) {
            $key = "storefront.{$group}.{$word}";
            $words[$word] = ClientLanguages::translation($key, $locale) ?? (string) __($key, [], 'en');
        }

        return $words;
    }

    /**
     * A text in the preview language, else the client's default language, else any, like the app.
     */
    public static function text(mixed $text, string $locale, string $fallback = 'en'): ?string
    {
        return LocalizedText::pick($text, $locale, $fallback);
    }

    /**
     * Card 9.4: the address of an item's picture in a language: its picture for that language
     * (image_by_language), else its image.
     *
     * @param  array<string, mixed>  $item
     */
    public static function picture(array $item, string $locale): ?string
    {
        $own = is_array($item[StoredImage::PICTURES_BY_LANGUAGE] ?? null) ? ($item[StoredImage::PICTURES_BY_LANGUAGE][$locale] ?? null) : null;

        return self::image($own) ?? self::image($item['image'] ?? null);
    }

    /**
     * The address to draw an image at: a stored path on the portal's own host, an outside or
     * temporary upload URL as it is. Null (a plain placeholder) when the stored file is gone.
     */
    public static function image(mixed $image): ?string
    {
        $url = is_array($image) ? ($image['url'] ?? null) : $image;

        if (! is_string($url) || ($url = trim($url)) === '') {
            return null;
        }

        if (preg_match('#^(https?://|/)#i', $url)) {
            $url = StoredImage::toPath($url);
        }

        if (StoredImage::isUrl($url)) {
            return preg_match('#^https?://#i', $url) ? $url : null;
        }

        return StoredImage::exists($url) ? StoredImage::url($url, relative: true) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
