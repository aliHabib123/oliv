<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\LegacyBlockConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * /v1/home must answer byte-for-byte the same across the
 * card 2.3 code renames (HomeLayout -> HomeTab, home_layouts -> home_tabs).
 * The JSON under tests/Fixtures/home-api-snapshot was recorded on the code
 * before the rename. Rows are written with the query builder so the test does
 * not depend on model class names.
 *
 * Re-record only on purpose: UPDATE_SNAPSHOTS=1 php artisan test --filter HomeApiSnapshotTest
 * Re-recorded on card M3.1: only the theme block of v2-legacy-tenant.json changed (the grocery
 * theme moved to the Figma values); every other file and all sections are as recorded before.
 * Re-recorded on card 3.2: only the theme image_ratios gained `welcome` (3:4) in all four v2 files.
 * Card 3.7 removed /v1/home-layout (its v1-* files) and home_tabs.layout_data; the v2 files are unchanged.
 * Re-recorded on card 6.5: only theme tokens gained section_gap, font_weights and color_roles in all four v2 files.
 * Re-recorded on card 8.7: only home_layout was added (per the tenant's theme default) in all four v2 files.
 */
class HomeApiSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULT_BLOCKS = [
        ['type' => 'banner', 'data' => [
            'title' => 'New in',
            'subtitle' => 'Autumn edit',
            'image_url' => 'home-layout/hero.jpg',
            'cta_label' => 'Shop now',
            'cta_target_type' => 'product',
            'cta_target_id' => 'gid://shopify/Product/1',
        ]],
        ['type' => 'banner', 'data' => [
            'title' => 'Second slide',
            'image_url' => 'https://cdn.example.com/slide.jpg',
            'cta_target_type' => 'url',
            'cta_target_url' => 'https://shop.example.com/sale',
        ]],
        ['type' => 'category_grid', 'data' => [
            'title' => 'Categories',
            'categories' => [
                ['image_url' => 'home-layout/c.jpg', 'title' => 'Women', 'category_id' => 'gid://shopify/Collection/1'],
                ['image_url' => 'home-layout/d.jpg', 'title' => 'Men', 'category_id' => 'gid://shopify/Collection/2'],
            ],
        ]],
        ['type' => 'new_releases', 'data' => ['title' => 'New Arrivals', 'limit' => 10]],
        ['type' => 'product_list', 'data' => ['title' => 'Picks', 'products' => [['product_id' => 'gid://shopify/Product/2']]]],
        ['type' => 'promo_card', 'data' => ['image_url' => 'home-layout/p.jpg', 'title' => 'Sale', 'text' => 'Now on', 'cta_label' => 'Go']],
        ['type' => 'mini_banner', 'data' => ['image_url' => 'home-layout/m.jpg', 'url' => 'https://shop.example.com']],
        ['type' => 'mystery_block', 'data' => ['x' => 1]],
    ];

    private const WOMEN_BLOCKS = [
        ['type' => 'banner', 'data' => ['title' => 'Women', 'image_url' => 'home-layout/w.jpg', 'cta_target_type' => 'category', 'cta_target_id' => 'gid://shopify/Collection/1']],
        ['type' => 'product_list', 'data' => ['title' => 'Dresses', 'products' => [['product_id' => 'gid://shopify/Product/9']]]],
    ];

    private const MEN_BLOCKS = [
        ['type' => 'new_releases', 'data' => ['title' => 'Men new in', 'limit' => 4]],
    ];

    private const LEGACY_TENANT_BLOCKS = [
        ['type' => 'promo_card', 'data' => ['image_url' => 'home-layout/legacy.jpg', 'title' => 'Legacy', 'text' => 'From tenants.home_layout']],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        Storage::fake('public', ['url' => 'https://cdn.test/storage']);

        // Served images must exist on the disk (card 3.19).
        foreach (['hero', 'a', 'b', 'c', 'd', 'm', 'p', 'w', 'legacy'] as $name) {
            Storage::disk('public')->put("home-layout/{$name}.jpg", 'jpg');
        }
    }

    /**
     * Fashion client with a default tab, an active Women tab and a hidden Men tab;
     * grocery client with only the legacy tenants.home_layout.
     *
     * @return array{0: Tenant, 1: Tenant}
     */
    private function seedClients(): array
    {
        $fashion = Tenant::create(['name' => 'Fashion client', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $grocery = Tenant::create(['name' => 'Grocery client', 'status' => 'active', 'theme_id' => Theme::where('key', 'grocery')->value('id')]);

        $grocery->forceFill(['home_layout' => self::LEGACY_TENANT_BLOCKS])->save();

        $table = $this->tabsTable();
        $now = now();

        foreach ([
            [null, null, true, self::DEFAULT_BLOCKS, 'active'],
            ['women', 'Women', false, self::WOMEN_BLOCKS, 'active'],
            ['men', 'Men', false, self::MEN_BLOCKS, 'inactive'],
        ] as [$handle, $title, $isDefault, $blocks, $status]) {
            $id = DB::table($table)->insertGetId([
                'tenant_id' => $fashion->id,
                'category_handle' => $handle,
                'category_gid' => $handle ? "gid://shopify/Collection/{$handle}" : null,
                'category_title' => $title,
                'is_default' => $isDefault,
                'sections' => null,
                'name' => ($title ?? 'Default').' tab',
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Card 3.7: tabs keep only sections; these are what the legacy blocks converted to at serve time.
            DB::table($table)->where('id', $id)->update(['sections' => json_encode(
                (new LegacyBlockConverter)->convert($blocks, ['tenant_id' => $fashion->id, 'home_tab_id' => $id]),
            )]);
        }

        return [$fashion, $grocery];
    }

    private function tabsTable(): string
    {
        return DB::getSchemaBuilder()->hasTable('home_tabs') ? 'home_tabs' : 'home_layouts';
    }

    /**
     * @return array<string, string>
     */
    private function requests(Tenant $fashion, Tenant $grocery): array
    {
        return [
            'v2-default' => "{$fashion->app_key}|/api/v1/home",
            'v2-women' => "{$fashion->app_key}|/api/v1/home?category=women",
            'v2-men-hidden' => "{$fashion->app_key}|/api/v1/home?category=men",
            'v2-legacy-tenant' => "{$grocery->app_key}|/api/v1/home",
        ];
    }

    public function test_home_endpoints_match_the_pre_rename_snapshot(): void
    {
        [$fashion, $grocery] = $this->seedClients();

        $dir = dirname(__DIR__).'/Fixtures/home-api-snapshot';
        $update = (bool) getenv('UPDATE_SNAPSHOTS');

        foreach ($this->requests($fashion, $grocery) as $name => $request) {
            [$appKey, $uri] = explode('|', $request, 2);

            // Twice: the first answer is built, the second comes from the cache.
            foreach (['built', 'cached'] as $pass) {
                $response = $this->getJson($uri, ['X-App-Key' => $appKey]);
                $response->assertOk();

                $json = json_encode($response->json(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
                $file = "{$dir}/{$name}.json";

                if ($update && $pass === 'built') {
                    is_dir($dir) || mkdir($dir, 0755, true);
                    file_put_contents($file, $json);
                }

                $this->assertFileExists($file, "Missing snapshot {$name}; record it on the pre-rename code.");
                $this->assertSame(file_get_contents($file), $json, "{$uri} ({$pass}) differs from the snapshot.");
            }
        }
    }
}
