<?php

namespace Database\Seeders;

use App\Models\Theme;
use Illuminate\Database\Seeder;

class ThemeSeeder extends Seeder
{
    /**
     * Creates missing built-in themes and adds keys they lack (e.g. a new token), never replacing
     * an existing value: staff edit themes on the Design system page (card 6.5), and changing
     * shipped values is the job of a data migration. Only a real change saves (and bumps every
     * client's cache); MySQL reorders JSON object keys, so comparison ignores key order.
     */
    public function run(): void
    {
        foreach (self::themes() as $attributes) {
            $theme = Theme::firstOrNew(['key' => $attributes['key']]);

            if (! $theme->exists) {
                $theme->fill($attributes)->save();

                continue;
            }

            $filled = [];

            foreach ($attributes as $name => $value) {
                $filled[$name] = self::addMissing($theme->getAttribute($name), $value);
            }

            if (self::normalize($theme->only(array_keys($attributes))) !== self::normalize($filled)) {
                $theme->fill($filled)->save();
            }
        }
    }

    /** The existing value, with any object keys of $default it lacks added (recursively). */
    private static function addMissing(mixed $existing, mixed $default): mixed
    {
        if ($existing === null) {
            return $default;
        }

        if (! is_array($existing) || ! is_array($default) || array_is_list($existing) || array_is_list($default)) {
            return $existing;
        }

        foreach ($default as $key => $value) {
            $existing[$key] = array_key_exists($key, $existing) ? self::addMissing($existing[$key], $value) : $value;
        }

        return $existing;
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::normalize(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Built-in themes; values match the theme objects in contracts/fixtures/home-v2/.
     *
     * @return list<array<string, mixed>>
     */
    public static function themes(): array
    {
        return [
            [
                'key' => 'fashion',
                'version' => 1,
                'name' => 'Fashion',
                'tokens' => [
                    'colors' => [
                        'primary' => '#252621',
                        'on_primary' => '#FFFFFF',
                        'secondary' => '#B98B69',
                        'on_secondary' => '#FFFFFF',
                        'background' => '#FFFFFF',
                        'surface' => '#F7F5F2',
                        'on_surface' => '#252621',
                        'text_primary' => '#252621',
                        'text_secondary' => '#6E6B66',
                        'border' => '#E4E0DA',
                        'accent' => '#B98B69',
                        'sale' => '#C0392B',
                        'success' => '#2E7D32',
                        'warning' => '#ED6C02',
                        'error' => '#D32F2F',
                    ],
                    'typography' => [
                        'font_family' => ['en' => 'Montserrat', 'ar' => 'Tajawal'],
                        'scale' => [
                            'display' => ['size' => 32, 'weight' => 600, 'line_height' => 1.2],
                            'headline' => ['size' => 24, 'weight' => 600, 'line_height' => 1.25],
                            'title' => ['size' => 18, 'weight' => 600, 'line_height' => 1.3],
                            'body' => ['size' => 14, 'weight' => 400, 'line_height' => 1.5],
                            'label' => ['size' => 12, 'weight' => 500, 'line_height' => 1.3],
                            'caption' => ['size' => 11, 'weight' => 400, 'line_height' => 1.3],
                        ],
                    ],
                    'radius' => [
                        'sm' => 2,
                        'md' => 4,
                        'lg' => 8,
                        'pill' => 999,
                    ],
                    'spacing' => [
                        'xs' => 4,
                        'sm' => 8,
                        'md' => 16,
                        'lg' => 24,
                        'xl' => 32,
                    ],
                    // Card 6.5 (themes v1.3): edited on the staff Design system page.
                    'section_gap' => 'md',
                    'font_weights' => ['heading' => 600, 'price' => 600, 'button' => 500],
                    'color_roles' => ['selected_tab' => 'accent', 'price' => 'accent', 'button' => 'primary'],
                ],
                'image_ratios' => [
                    'hero' => '4:5',
                    'banner' => '16:9',
                    'banner_half' => '3:4',
                    'tile' => '3:4',
                    'logo' => '1:1',
                    'welcome' => '3:4',
                ],
                'allowed_sections' => [
                    ['type' => 'announcement_bar', 'max' => 1],
                    ['type' => 'hero', 'max' => 1],
                    ['type' => 'shop_by_category', 'max' => 2],
                    ['type' => 'shop_by_brand', 'max' => 1],
                    ['type' => 'product_rail', 'max' => null],
                    ['type' => 'promo_banner', 'max' => null],
                    ['type' => 'banner_pair', 'max' => null],
                ],
                'default_order' => [
                    'announcement_bar',
                    'hero',
                    'shop_by_category',
                    'product_rail',
                    'banner_pair',
                    'shop_by_brand',
                    'promo_banner',
                    'product_rail',
                ],
            ],
            [
                'key' => 'grocery',
                'version' => 1,
                'name' => 'Grocery',
                // Card M3.1: values from the Grocery Figma (documentation/GROCERY_FIGMA_INVENTORY.md in the app repo)
                'tokens' => [
                    'colors' => [
                        'primary' => '#1D1D1B',
                        'on_primary' => '#FFFFFF',
                        'secondary' => '#FFED00',
                        'on_secondary' => '#1D1D1B',
                        'background' => '#F9F9F9',
                        'surface' => '#FFFFFF',
                        'on_surface' => '#1D1D1B',
                        'text_primary' => '#1D1D1B',
                        'text_secondary' => '#777777',
                        'border' => '#D9D9D9',
                        'accent' => '#FFED00',
                        'sale' => '#DA2929',
                        'success' => '#008000',
                        'warning' => '#F59E0B',
                        'error' => '#DA2929',
                        'sale_surface' => '#FFECEC',
                        'surface_variant' => '#E9E9E9',
                        'info' => '#004AB0',
                        'app_bar' => '#1D1D1B',
                        'on_app_bar' => '#FFFFFF',
                    ],
                    'typography' => [
                        'font_family' => ['en' => 'Nunito Sans', 'ar' => 'Cairo'],
                        'scale' => [
                            'display' => ['size' => 24, 'weight' => 800, 'line_height' => 1.17],
                            'headline' => ['size' => 20, 'weight' => 800, 'line_height' => 1.2],
                            'title' => ['size' => 16, 'weight' => 800, 'line_height' => 1.25],
                            'body' => ['size' => 14, 'weight' => 400, 'line_height' => 1.29],
                            'label' => ['size' => 12, 'weight' => 800, 'line_height' => 1.33],
                            'caption' => ['size' => 10, 'weight' => 400, 'line_height' => 1.2],
                            'button' => ['size' => 14, 'weight' => 800, 'line_height' => 1.29],
                            'button_small' => ['size' => 12, 'weight' => 800, 'line_height' => 1.33],
                        ],
                    ],
                    'radius' => [
                        'sm' => 4,
                        'md' => 8,
                        'lg' => 12,
                        'pill' => 999,
                    ],
                    'spacing' => [
                        'xs' => 4,
                        'sm' => 8,
                        'md' => 12,
                        'lg' => 16,
                        'xl' => 24,
                    ],
                    'section_gap' => 'xl',
                    'font_weights' => ['heading' => 800, 'price' => 800, 'button' => 800],
                    'color_roles' => ['selected_tab' => 'primary', 'price' => 'text_primary', 'button' => 'primary'],
                    'elevation' => [
                        'card' => ['x' => 0, 'y' => 4, 'blur' => 7, 'spread' => -1, 'color' => '#6363630A'],
                        'bar' => ['x' => 0, 'y' => -4, 'blur' => 7, 'spread' => -1, 'color' => '#6363630A'],
                    ],
                ],
                'image_ratios' => [
                    'hero' => '12:5',
                    'banner' => '7:3',
                    'banner_half' => '9:5',
                    'tile' => '1:1',
                    'logo' => '1:1',
                    'product' => '9:8',
                    'product_gallery' => '3:2',
                    'banner_strip' => '11:3',
                    'banner_third' => '6:5',
                    'tile_wide' => '7:5',
                    'tile_portrait' => '14:15',
                    'welcome' => '3:4',
                ],
                'allowed_sections' => [
                    ['type' => 'announcement_bar', 'max' => 1],
                    ['type' => 'hero', 'max' => 2],
                    ['type' => 'tile_rail', 'max' => 3],
                    ['type' => 'shop_by_category', 'max' => 2],
                    ['type' => 'shop_by_brand', 'max' => 1],
                    ['type' => 'product_rail', 'max' => 8],
                    ['type' => 'promo_banner', 'max' => 4],
                    ['type' => 'banner_pair', 'max' => 2],
                    ['type' => 'banner_grid', 'max' => 4],
                ],
                'default_order' => [
                    'hero',
                    'tile_rail',
                    'shop_by_category',
                    'product_rail',
                    'promo_banner',
                    'product_rail',
                    'banner_grid',
                    'product_rail',
                    'promo_banner',
                    'product_rail',
                ],
            ],
        ];
    }
}
