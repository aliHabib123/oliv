<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Card M3.1: moves the built-in grocery theme from the 2.2 placeholder values to the Grocery
 * Figma (black + yellow, Nunito Sans / Cairo, themes contract v1.1 tokens, tile_rail and
 * banner_grid allowed). Values are frozen here, like the 2.2 snapshot migration, so later
 * seeder edits do not change what this migration does; down() puts the 2.2 values back.
 *
 * Only the grocery row is touched. Its id stays the same, so clients and presets on the
 * grocery theme keep pointing at it. Cached /v1/home answers pick the change up within
 * HomeTabCache::TTL (5 minutes).
 */
return new class extends Migration
{
    private const FIGMA = [
        'version' => 1,
        'name' => 'Grocery',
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
                'font_family' => [
                    'en' => 'Nunito Sans',
                    'ar' => 'Cairo',
                ],
                'scale' => [
                    'display' => [
                        'size' => 24,
                        'weight' => 800,
                        'line_height' => 1.17,
                    ],
                    'headline' => [
                        'size' => 20,
                        'weight' => 800,
                        'line_height' => 1.2,
                    ],
                    'title' => [
                        'size' => 16,
                        'weight' => 800,
                        'line_height' => 1.25,
                    ],
                    'body' => [
                        'size' => 14,
                        'weight' => 400,
                        'line_height' => 1.29,
                    ],
                    'label' => [
                        'size' => 12,
                        'weight' => 800,
                        'line_height' => 1.33,
                    ],
                    'caption' => [
                        'size' => 10,
                        'weight' => 400,
                        'line_height' => 1.2,
                    ],
                    'button' => [
                        'size' => 14,
                        'weight' => 800,
                        'line_height' => 1.29,
                    ],
                    'button_small' => [
                        'size' => 12,
                        'weight' => 800,
                        'line_height' => 1.33,
                    ],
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
            'elevation' => [
                'card' => [
                    'x' => 0,
                    'y' => 4,
                    'blur' => 7,
                    'spread' => -1,
                    'color' => '#6363630A',
                ],
                'bar' => [
                    'x' => 0,
                    'y' => -4,
                    'blur' => 7,
                    'spread' => -1,
                    'color' => '#6363630A',
                ],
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
        ],
        'allowed_sections' => [
            [
                'type' => 'announcement_bar',
                'max' => 1,
            ],
            [
                'type' => 'hero',
                'max' => 2,
            ],
            [
                'type' => 'tile_rail',
                'max' => 3,
            ],
            [
                'type' => 'shop_by_category',
                'max' => 2,
            ],
            [
                'type' => 'shop_by_brand',
                'max' => 1,
            ],
            [
                'type' => 'product_rail',
                'max' => 8,
            ],
            [
                'type' => 'promo_banner',
                'max' => 4,
            ],
            [
                'type' => 'banner_pair',
                'max' => 2,
            ],
            [
                'type' => 'banner_grid',
                'max' => 4,
            ],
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
    ];

    private const V1 = [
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
                'font_family' => [
                    'en' => 'Poppins',
                    'ar' => 'Cairo',
                ],
                'scale' => [
                    'display' => [
                        'size' => 28,
                        'weight' => 700,
                        'line_height' => 1.2,
                    ],
                    'headline' => [
                        'size' => 22,
                        'weight' => 700,
                        'line_height' => 1.25,
                    ],
                    'title' => [
                        'size' => 16,
                        'weight' => 600,
                        'line_height' => 1.3,
                    ],
                    'body' => [
                        'size' => 14,
                        'weight' => 400,
                        'line_height' => 1.45,
                    ],
                    'label' => [
                        'size' => 12,
                        'weight' => 600,
                        'line_height' => 1.3,
                    ],
                    'caption' => [
                        'size' => 11,
                        'weight' => 400,
                        'line_height' => 1.3,
                    ],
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
            [
                'type' => 'announcement_bar',
                'max' => 1,
            ],
            [
                'type' => 'hero',
                'max' => 1,
            ],
            [
                'type' => 'shop_by_category',
                'max' => 1,
            ],
            [
                'type' => 'shop_by_brand',
                'max' => 1,
            ],
            [
                'type' => 'product_rail',
                'max' => 8,
            ],
            [
                'type' => 'promo_banner',
                'max' => 4,
            ],
            [
                'type' => 'banner_pair',
                'max' => 2,
            ],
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
    ];

    public function up(): void
    {
        $this->write(self::FIGMA);
    }

    public function down(): void
    {
        $this->write(self::V1);
    }

    private function write(array $theme): void
    {
        $now = now();
        $row = [
            'version' => $theme['version'],
            'name' => $theme['name'],
            'tokens' => json_encode($theme['tokens']),
            'image_ratios' => json_encode($theme['image_ratios']),
            'allowed_sections' => json_encode($theme['allowed_sections']),
            'default_order' => json_encode($theme['default_order']),
            'updated_at' => $now,
        ];

        if (DB::table('themes')->where('key', 'grocery')->exists()) {
            DB::table('themes')->where('key', 'grocery')->update($row);

            return;
        }

        DB::table('themes')->insert([...$row, 'key' => 'grocery', 'created_at' => $now]);
    }
};
