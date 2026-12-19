<?php

namespace App\Services\Home;

use App\Models\Preset;
use App\Models\Theme;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Card 6.13: the starter templates every theme ships with, so a new client's Home screen is
 * never empty; the one source of their content. Shipped by a migration (card 8.1) so every
 * deploy has them, and by StarterPresetSeeder on a fresh install. addMissing() adds the ones
 * that are missing (by theme and name) and never touches an existing preset, which staff may
 * have edited; changing shipped content later is a data migration's job, like ThemeSeeder.
 *
 * Sections use only what needs no pictures: texts, and lists that fill from the client's own
 * store (category menu, brands, newest products). A `collection` number (1, 2, ...) makes a
 * product row of the client's Nth collection, left out when the store has none
 * (StarterHome). Texts are {en, ar} and reach the client in their languages.
 * The first template of a theme is the one preselected at sign-up.
 */
class StarterTemplates
{
    /**
     * Runs inside a migration (card 8.1), so it fills only the preset columns that exist at that
     * point of a fresh migrate; a field added to presets later is filled by its own migration.
     */
    public static function addMissing(): void
    {
        $themes = Theme::pluck('id', 'key');
        $columns = array_flip(Schema::getColumnListing('presets'));

        foreach (self::templates() as $themeKey => $templates) {
            if (! isset($themes[$themeKey])) {
                continue;
            }

            foreach ($templates as $template) {
                $themeId = $themes[$themeKey];

                if (Preset::where('theme_id', $themeId)->where('name', $template['name'])->exists()) {
                    continue;
                }

                // Card 8.4: an industry has at most Preset::MAX_ACTIVE_PER_THEME active templates; a
                // starter that would go over it is added switched off, for staff to turn on instead of another.
                $active = Preset::activeCountForTheme($themeId) < Preset::MAX_ACTIVE_PER_THEME;

                if (! $active) {
                    Log::warning('Starter template added switched off: its industry already has the most active templates', [
                        'theme' => $themeKey,
                        'template' => $template['name'],
                    ]);
                }

                Preset::create([
                    'theme_id' => $themeId,
                    'name' => $template['name'],
                    ...array_intersect_key([
                        'description' => $template['description'],
                        'best_for' => $template['best_for'],
                        'sections' => $template['sections'],
                        'is_active' => $active,
                    ], $columns),
                ]);
            }
        }
    }

    /**
     * Starter templates by theme key, in the order clients see them.
     *
     * @return array<string, list<array{name: string, description: string, best_for: string, sections: list<array<string, mixed>>}>>
     */
    public static function templates(): array
    {
        $announcement = fn (string $en, string $ar): array => [
            'type' => 'announcement_bar',
            'props' => ['messages' => [['text' => ['en' => $en, 'ar' => $ar]]]],
        ];
        $categories = fn (string $en, string $ar, array $extra = []): array => [
            'type' => 'shop_by_category',
            'props' => ['title' => ['en' => $en, 'ar' => $ar], 'source' => ['type' => 'menu'], 'items' => [], ...$extra],
        ];
        $brands = fn (): array => [
            'type' => 'shop_by_brand',
            'props' => ['title' => ['en' => 'Shop by brand', 'ar' => 'تسوق حسب العلامة'], 'source' => ['type' => 'brands'], 'items' => []],
        ];
        $newest = fn (string $en, string $ar, int $limit = 10, array $extra = []): array => [
            'type' => 'product_rail',
            'props' => ['title' => ['en' => $en, 'ar' => $ar], 'source' => ['type' => 'newest'], 'limit' => $limit, ...$extra],
        ];
        // A product row of the client's Nth collection, titled with the collection's name.
        $collection = fn (int $number): array => [
            'type' => 'product_rail',
            'collection' => $number,
            'props' => ['limit' => 10],
        ];

        return [
            'fashion' => [
                [
                    'name' => 'Classic',
                    'description' => 'A calm start: your categories first, then your newest products and the brands you sell.',
                    'best_for' => 'stores with many categories and brands',
                    'sections' => [
                        $announcement('Free delivery on your first order', 'توصيل مجاني لطلبك الأول'),
                        $categories('Shop by category', 'تسوق حسب الفئة'),
                        $newest('New in', 'وصل حديثاً'),
                        $collection(1),
                        $brands(),
                    ],
                ],
                [
                    'name' => 'Showcase',
                    'description' => 'Products first: your newest pieces and two collections up top, categories in a grid below.',
                    'best_for' => 'brands that lead with new arrivals',
                    'sections' => [
                        $announcement('New pieces arrive every week', 'قطع جديدة كل أسبوع'),
                        $newest('Just landed', 'وصل للتو', 8),
                        $collection(1),
                        $categories('Browse categories', 'تصفح الفئات', ['layout' => 'grid', 'columns' => 3]),
                        $collection(2),
                    ],
                ],
            ],
            'grocery' => [
                [
                    'name' => 'Fresh market',
                    'description' => 'Categories in a grid so shoppers find aisles fast, then new arrivals and your collections.',
                    'best_for' => 'supermarkets with many aisles',
                    'sections' => [
                        $announcement('Fresh groceries delivered to your door', 'مشتريات طازجة تصلك إلى بابك'),
                        $categories('Shop by category', 'تسوق حسب الفئة', ['layout' => 'grid', 'columns' => 4, 'show_view_all' => true]),
                        $newest('Fresh arrivals', 'وصل حديثاً', 10),
                        $collection(1),
                        $collection(2),
                    ],
                ],
                [
                    'name' => 'Weekly deals',
                    'description' => 'Puts offers first: a highlighted deals row, then your categories, collection and brands.',
                    'best_for' => 'stores that run weekly offers',
                    'sections' => [
                        $announcement('Weekly deals on your favourites', 'عروض أسبوعية على مشترياتك المفضلة'),
                        $newest('Deals this week', 'عروض هذا الأسبوع', 10, ['layout' => 'compact', 'background' => 'sale_surface']),
                        $categories('Shop by category', 'تسوق حسب الفئة'),
                        $collection(1),
                        $brands(),
                    ],
                ],
            ],
        ];
    }
}
