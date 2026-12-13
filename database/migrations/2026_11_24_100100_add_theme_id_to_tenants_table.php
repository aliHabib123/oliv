<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inserts the built-in themes as they were at v1 (frozen here, so later seeder edits do not change
 * what this migration does), then points every client at the default theme.
 */
return new class extends Migration
{
    private const THEMES = [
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
                    'font_family' => [
                        'en' => 'Montserrat',
                        'ar' => 'Tajawal',
                    ],
                    'scale' => [
                        'display' => [
                            'size' => 32,
                            'weight' => 600,
                            'line_height' => 1.2,
                        ],
                        'headline' => [
                            'size' => 24,
                            'weight' => 600,
                            'line_height' => 1.25,
                        ],
                        'title' => [
                            'size' => 18,
                            'weight' => 600,
                            'line_height' => 1.3,
                        ],
                        'body' => [
                            'size' => 14,
                            'weight' => 400,
                            'line_height' => 1.5,
                        ],
                        'label' => [
                            'size' => 12,
                            'weight' => 500,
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
                    'max' => 2,
                ],
                [
                    'type' => 'shop_by_brand',
                    'max' => 1,
                ],
                [
                    'type' => 'product_rail',
                    'max' => null,
                ],
                [
                    'type' => 'promo_banner',
                    'max' => null,
                ],
                [
                    'type' => 'banner_pair',
                    'max' => null,
                ],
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
        ],
    ];

    public function up(): void
    {
        $now = now();

        DB::table('themes')->insertOrIgnore(array_map(fn (array $theme) => [
            ...$theme,
            'tokens' => json_encode($theme['tokens']),
            'image_ratios' => json_encode($theme['image_ratios']),
            'allowed_sections' => json_encode($theme['allowed_sections']),
            'default_order' => json_encode($theme['default_order']),
            'created_at' => $now,
            'updated_at' => $now,
        ], self::THEMES));

        Schema::table('tenants', function (Blueprint $table): void {
            $table->foreignId('theme_id')->nullable()->after('status')->constrained('themes')->nullOnDelete();
        });

        DB::table('tenants')->whereNull('theme_id')->update([
            'theme_id' => DB::table('themes')->where('key', 'fashion')->value('id'),
        ]);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('theme_id');
        });
    }
};
