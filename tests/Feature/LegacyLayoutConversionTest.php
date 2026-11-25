<?php

namespace Tests\Feature;

use App\Models\HomeLayout;
use App\Models\Tenant;
use App\Services\Home\LegacyLayoutConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

class LegacyLayoutConversionTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const MIGRATION = 'database/migrations/2026_11_24_110100_convert_home_layouts_to_sections.php';

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        Storage::forgetDisk('public');
    }

    public static function legacyBlocks(): array
    {
        return [
            'banner -> hero' => [
                ['type' => 'banner', 'data' => [
                    'title' => 'New in',
                    'subtitle' => '',
                    'image_url' => 'home-layout/hero.jpg',
                    'cta_label' => 'Shop',
                    'cta_target_type' => 'category',
                    'cta_target_id' => 'gid://shopify/Collection/1',
                ]],
                ['type' => 'hero', 'props' => ['slides' => [[
                    'image' => ['url' => 'https://cdn.test/storage/home-layout/hero.jpg', 'ratio' => 'hero'],
                    'badge' => ['en' => 'New in', 'ar' => null],
                    'link' => ['type' => 'category', 'value' => 'gid://shopify/Collection/1'],
                    'cta_label' => ['en' => 'Shop', 'ar' => null],
                ]]]],
            ],
            'banner with url target' => [
                ['type' => 'banner', 'data' => [
                    'image_url' => 'https://images.example.com/a.jpg',
                    'cta_target_type' => 'url',
                    'cta_target_url' => 'https://shop.example.com/sale',
                ]],
                ['type' => 'hero', 'props' => ['slides' => [[
                    'image' => ['url' => 'https://images.example.com/a.jpg', 'ratio' => 'hero'],
                    'link' => ['type' => 'url', 'value' => 'https://shop.example.com/sale'],
                ]]]],
            ],
            'category_grid -> shop_by_category' => [
                ['type' => 'category_grid', 'data' => [
                    'title' => 'Shop by category',
                    'categories' => [
                        ['image_url' => 'home-layout/women.jpg', 'title' => 'Women', 'category_id' => 'gid://shopify/Collection/10'],
                        ['image_url' => null, 'title' => 'Men', 'category_id' => 'gid://shopify/Collection/11'],
                        ['title' => 'No id'],
                    ],
                ]],
                ['type' => 'shop_by_category', 'props' => [
                    'title' => ['en' => 'Shop by category', 'ar' => null],
                    'items' => [
                        [
                            'link' => ['type' => 'category', 'value' => 'gid://shopify/Collection/10'],
                            'title' => ['en' => 'Women', 'ar' => null],
                            'image' => ['url' => 'https://cdn.test/storage/home-layout/women.jpg', 'ratio' => 'tile'],
                        ],
                        [
                            'link' => ['type' => 'category', 'value' => 'gid://shopify/Collection/11'],
                            'title' => ['en' => 'Men', 'ar' => null],
                        ],
                    ],
                ]],
            ],
            'product_list -> product_rail manual' => [
                ['type' => 'product_list', 'data' => [
                    'title' => 'Our picks',
                    'products' => [
                        ['product_id' => 'gid://shopify/Product/1'],
                        ['product_id' => 'gid://shopify/Product/2'],
                        ['product_id' => 'gid://shopify/Product/1'],
                    ],
                ]],
                ['type' => 'product_rail', 'props' => [
                    'title' => ['en' => 'Our picks', 'ar' => null],
                    'source' => ['type' => 'manual', 'product_ids' => ['gid://shopify/Product/1', 'gid://shopify/Product/2']],
                    'limit' => 2,
                ]],
            ],
            'new_releases -> product_rail newest' => [
                ['type' => 'new_releases', 'data' => ['title' => 'New Arrivals', 'limit' => '12']],
                ['type' => 'product_rail', 'props' => [
                    'title' => ['en' => 'New Arrivals', 'ar' => null],
                    'source' => ['type' => 'newest'],
                    'limit' => 12,
                ]],
            ],
            'promo_card -> promo_banner' => [
                ['type' => 'promo_card', 'data' => [
                    'image_url' => 'home-layout/promo.jpg',
                    'title' => 'Summer sale',
                    'text' => 'Up to 50% off',
                    'cta_label' => 'Shop the sale',
                    'cta_target_type' => 'brand',
                    'cta_target_id' => 'Acme',
                ]],
                ['type' => 'promo_banner', 'props' => [
                    'image' => ['url' => 'https://cdn.test/storage/home-layout/promo.jpg', 'ratio' => 'banner'],
                    'title' => ['en' => 'Summer sale', 'ar' => null],
                    'text' => ['en' => 'Up to 50% off', 'ar' => null],
                    'link' => ['type' => 'brand', 'value' => 'Acme'],
                    'cta_label' => ['en' => 'Shop the sale', 'ar' => null],
                ]],
            ],
            'promo_card without target drops cta_label' => [
                ['type' => 'promo_card', 'data' => [
                    'image_url' => 'home-layout/promo.jpg',
                    'title' => 'Hello',
                    'cta_label' => 'Go',
                    'cta_target_type' => 'none',
                ]],
                ['type' => 'promo_banner', 'props' => [
                    'image' => ['url' => 'https://cdn.test/storage/home-layout/promo.jpg', 'ratio' => 'banner'],
                    'title' => ['en' => 'Hello', 'ar' => null],
                ]],
            ],
            'mini_banner -> promo_banner' => [
                ['type' => 'mini_banner', 'data' => ['image_url' => 'home-layout/mini.jpg', 'url' => 'https://shop.example.com/x']],
                ['type' => 'promo_banner', 'props' => [
                    'image' => ['url' => 'https://cdn.test/storage/home-layout/mini.jpg', 'ratio' => 'banner'],
                    'link' => ['type' => 'url', 'value' => 'https://shop.example.com/x'],
                ]],
            ],
        ];
    }

    #[DataProvider('legacyBlocks')]
    public function test_legacy_block_maps_to_section(array $block, array $expected): void
    {
        $sections = (new LegacyLayoutConverter)->convert([$block]);

        $this->assertSame([[
            'id' => 'sec_1',
            'type' => $expected['type'],
            'version' => 1,
            'visible' => true,
            'props' => $expected['props'],
        ]], $sections);

        $validator = new JsonSchemaValidator(self::BASE_URI, dirname(__DIR__, 2).'/contracts');
        $data = json_decode(json_encode($sections[0]), false);

        $this->assertSame([], $validator->validate($data, self::BASE_URI."sections/v1/{$expected['type']}.schema.json"));
    }

    public static function unmappableBlocks(): array
    {
        return [
            'unknown type' => [['type' => 'video', 'data' => ['url' => 'https://x.test/v.mp4']]],
            'banner without image' => [['type' => 'banner', 'data' => ['title' => 'Hi']]],
            'promo without image' => [['type' => 'promo_card', 'data' => ['title' => 'Hi']]],
            'empty category grid' => [['type' => 'category_grid', 'data' => ['title' => 'Cats', 'categories' => []]]],
            'empty product list' => [['type' => 'product_list', 'data' => ['products' => []]]],
            'not a block' => ['just a string'],
        ];
    }

    #[DataProvider('unmappableBlocks')]
    public function test_unmappable_blocks_are_skipped_and_logged(mixed $block): void
    {
        Log::spy();

        $sections = (new LegacyLayoutConverter)->convert([
            $block,
            ['type' => 'new_releases', 'data' => ['limit' => 5]],
        ], ['tenant_id' => 7]);

        $this->assertCount(1, $sections);
        $this->assertSame('product_rail', $sections[0]['type']);
        $this->assertSame('sec_2', $sections[0]['id']);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => $context['tenant_id'] === 7 && $context['position'] === 1);
    }

    public function test_string_block_keys_become_stable_unique_ids(): void
    {
        $sections = (new LegacyLayoutConverter)->convert([
            '1f3c-AB' => ['type' => 'new_releases', 'data' => []],
            '1f3cab' => ['type' => 'new_releases', 'data' => []],
        ]);

        $this->assertSame(['sec_1f3cab', 'sec_1f3cab_2'], array_column($sections, 'id'));
    }

    private static function banner(string $name, array $data = []): array
    {
        return ['type' => 'banner', 'data' => ['image_url' => "home-layout/{$name}.jpg", 'title' => ucfirst($name), ...$data]];
    }

    private function assertValidSections(array $sections): void
    {
        $validator = new JsonSchemaValidator(self::BASE_URI, dirname(__DIR__, 2).'/contracts');

        foreach ($sections as $section) {
            $this->assertSame([], $validator->validate(json_decode(json_encode($section), false), self::BASE_URI."sections/v1/{$section['type']}.schema.json"));
        }
    }

    public function test_consecutive_banners_become_one_hero_with_a_slide_each(): void
    {
        $sections = (new LegacyLayoutConverter)->convert([
            self::banner('one'),
            self::banner('two', ['cta_target_type' => 'product', 'cta_target_id' => 'gid://shopify/Product/2']),
            self::banner('three'),
            ['type' => 'new_releases', 'data' => []],
        ]);

        $this->assertSame(['hero', 'product_rail'], array_column($sections, 'type'));
        $this->assertSame(['sec_1', 'sec_4'], array_column($sections, 'id'));
        $this->assertSame(
            ['https://cdn.test/storage/home-layout/one.jpg', 'https://cdn.test/storage/home-layout/two.jpg', 'https://cdn.test/storage/home-layout/three.jpg'],
            array_column(array_column($sections[0]['props']['slides'], 'image'), 'url'),
        );
        $this->assertSame(['type' => 'product', 'value' => 'gid://shopify/Product/2'], $sections[0]['props']['slides'][1]['link']);
        $this->assertValidSections($sections);
    }

    public function test_banners_that_cannot_join_the_hero_become_promo_banners(): void
    {
        $blocks = [self::banner('first'), ['type' => 'new_releases', 'data' => []]];

        foreach (range(1, 11) as $i) {
            $blocks[] = self::banner("b{$i}", ['subtitle' => "Sub {$i}"]);
        }

        $sections = (new LegacyLayoutConverter)->convert($blocks);

        $this->assertSame(
            ['hero', 'product_rail', ...array_fill(0, 11, 'promo_banner')],
            array_column($sections, 'type'),
        );
        $this->assertCount(1, $sections[0]['props']['slides']);
        $this->assertSame([
            'image' => ['url' => 'https://cdn.test/storage/home-layout/b1.jpg', 'ratio' => 'banner'],
            'title' => ['en' => 'B1', 'ar' => null],
            'text' => ['en' => 'Sub 1', 'ar' => null],
        ], $sections[2]['props']);
        $this->assertValidSections($sections);
    }

    public function test_a_hero_holds_at_most_ten_slides(): void
    {
        $sections = (new LegacyLayoutConverter)->convert(array_map(fn ($i) => self::banner("b{$i}"), range(1, 12)));

        $this->assertSame(['hero', 'promo_banner', 'promo_banner'], array_column($sections, 'type'));
        $this->assertCount(10, $sections[0]['props']['slides']);
        $this->assertValidSections($sections);
    }

    public function test_migration_converts_existing_layouts_idempotently_and_keeps_layout_data(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $blocks = [
            ['type' => 'new_releases', 'data' => ['title' => 'New', 'limit' => 8]],
            ['type' => 'unsupported', 'data' => []],
        ];

        $id = DB::table('home_layouts')->insertGetId([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'layout_data' => json_encode($blocks),
            'name' => 'Default Layout',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require base_path(self::MIGRATION);
        $migration->up();

        $row = DB::table('home_layouts')->find($id);
        $this->assertSame($blocks, json_decode($row->layout_data, true));
        $sections = json_decode($row->sections, true);
        $this->assertSame(['product_rail'], array_column($sections, 'type'));

        $edited = [[...$sections[0], 'visible' => false]];
        DB::table('home_layouts')->where('id', $id)->update(['sections' => json_encode($edited)]);

        $migration->up();

        $this->assertSame($edited, json_decode(DB::table('home_layouts')->find($id)->sections, true));
    }

    public function test_saving_legacy_blocks_refreshes_sections(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $layout = HomeLayout::create([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'name' => 'Default Layout',
            'layout_data' => [['type' => 'new_releases', 'data' => ['limit' => 4]]],
        ]);

        $this->assertSame(4, $layout->fresh()->sections[0]['props']['limit']);

        $layout->update(['layout_data' => [['type' => 'new_releases', 'data' => ['limit' => 9]]]]);

        $this->assertSame(9, $layout->fresh()->sections[0]['props']['limit']);
    }
}
