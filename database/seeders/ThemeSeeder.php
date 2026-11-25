<?php

namespace Database\Seeders;

use App\Models\Theme;
use Illuminate\Database\Seeder;

class ThemeSeeder extends Seeder
{
    public function run(): void
    {
        foreach (self::themes() as $attributes) {
            $theme = Theme::firstOrNew(['key' => $attributes['key']]);

            // MySQL reorders JSON object keys; only a real change may save (and bump every client's cache)
            if ($theme->exists && self::normalize($theme->only(array_keys($attributes))) === self::normalize($attributes)) {
                continue;
            }

            $theme->fill($attributes)->save();
        }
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
                ],
                'image_ratios' => [
                    'hero' => '4:5',
                    'banner' => '16:9',
                    'banner_half' => '3:4',
                    'tile' => '3:4',
                    'logo' => '1:1',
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
                'tokens' => [
                    'colors' => [
                        'primary' => '#1B8A4B',
                        'on_primary' => '#FFFFFF',
                        'secondary' => '#FFC727',
                        'on_secondary' => '#1F2933',
                        'background' => '#F6F8F7',
                        'surface' => '#FFFFFF',
                        'on_surface' => '#1F2933',
                        'text_primary' => '#1F2933',
                        'text_secondary' => '#5F6B76',
                        'border' => '#E1E7E4',
                        'accent' => '#FF7A00',
                        'sale' => '#E53935',
                        'success' => '#1B8A4B',
                        'warning' => '#F59E0B',
                        'error' => '#DC2626',
                    ],
                    'typography' => [
                        'font_family' => ['en' => 'Poppins', 'ar' => 'Cairo'],
                        'scale' => [
                            'display' => ['size' => 28, 'weight' => 700, 'line_height' => 1.2],
                            'headline' => ['size' => 22, 'weight' => 700, 'line_height' => 1.25],
                            'title' => ['size' => 16, 'weight' => 600, 'line_height' => 1.3],
                            'body' => ['size' => 14, 'weight' => 400, 'line_height' => 1.45],
                            'label' => ['size' => 12, 'weight' => 600, 'line_height' => 1.3],
                            'caption' => ['size' => 11, 'weight' => 400, 'line_height' => 1.3],
                        ],
                    ],
                    'radius' => [
                        'sm' => 6,
                        'md' => 12,
                        'lg' => 16,
                        'pill' => 999,
                    ],
                    'spacing' => [
                        'xs' => 4,
                        'sm' => 8,
                        'md' => 12,
                        'lg' => 16,
                        'xl' => 24,
                    ],
                ],
                'image_ratios' => [
                    'hero' => '16:9',
                    'banner' => '2:1',
                    'banner_half' => '1:1',
                    'tile' => '1:1',
                    'logo' => '1:1',
                ],
                'allowed_sections' => [
                    ['type' => 'announcement_bar', 'max' => 1],
                    ['type' => 'hero', 'max' => 1],
                    ['type' => 'shop_by_category', 'max' => 1],
                    ['type' => 'shop_by_brand', 'max' => 1],
                    ['type' => 'product_rail', 'max' => 8],
                    ['type' => 'promo_banner', 'max' => 4],
                    ['type' => 'banner_pair', 'max' => 2],
                ],
                'default_order' => [
                    'announcement_bar',
                    'hero',
                    'shop_by_category',
                    'product_rail',
                    'promo_banner',
                    'product_rail',
                    'banner_pair',
                    'product_rail',
                ],
            ],
        ];
    }
}
