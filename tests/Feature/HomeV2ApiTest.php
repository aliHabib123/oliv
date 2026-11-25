<?php

namespace Tests\Feature;

use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomeTabCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

class HomeV2ApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const HOME_SCHEMA = self::BASE_URI.'home/v2/home.schema.json';

    private const LEGACY_BLOCKS = [
        ['type' => 'banner', 'data' => [
            'title' => 'New in',
            'image_url' => 'home-layout/hero.jpg',
            'cta_target_type' => 'product',
            'cta_target_id' => 'gid://shopify/Product/1',
        ]],
        ['type' => 'category_grid', 'data' => [
            'title' => 'Categories',
            'categories' => [['image_url' => 'home-layout/c.jpg', 'title' => 'Women', 'category_id' => 'gid://shopify/Collection/1']],
        ]],
        ['type' => 'new_releases', 'data' => ['title' => 'New Arrivals', 'limit' => 10]],
        ['type' => 'product_list', 'data' => ['title' => 'Picks', 'products' => [['product_id' => 'gid://shopify/Product/2']]]],
        ['type' => 'promo_card', 'data' => ['image_url' => 'home-layout/p.jpg', 'title' => 'Sale', 'text' => 'Now on']],
        ['type' => 'mini_banner', 'data' => ['image_url' => 'home-layout/m.jpg', 'url' => 'https://shop.example.com']],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        Storage::forgetDisk('public');
    }

    private static function contractsDir(): string
    {
        return dirname(__DIR__, 2).'/contracts';
    }

    private static function fixture(string $name): array
    {
        return json_decode(file_get_contents(self::contractsDir()."/fixtures/home-v2/{$name}.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    private function tenant(string $theme = 'fashion'): Tenant
    {
        return Tenant::create([
            'name' => 'Client '.uniqid(),
            'status' => 'active',
            'theme_id' => Theme::where('key', $theme)->value('id'),
        ]);
    }

    private function layout(Tenant $tenant, array $attributes): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'name' => 'Default Layout',
            'status' => 'active',
            ...$attributes,
        ]);
    }

    private function section(string $id, string $type = 'product_rail', array $overrides = []): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'version' => 1,
            'visible' => true,
            'props' => ['source' => ['type' => 'newest'], 'limit' => 4],
            ...$overrides,
        ];
    }

    private function home(Tenant $tenant, string $query = '')
    {
        return $this->getJson('/api/v1/home'.$query, ['X-App-Key' => $tenant->app_key]);
    }

    private function assertMatchesHomeSchema(array $payload): void
    {
        $validator = new JsonSchemaValidator(self::BASE_URI, self::contractsDir());

        $this->assertSame([], $validator->validate(json_decode(json_encode($payload), false), self::HOME_SCHEMA));
    }

    public function test_migrated_legacy_layout_response_validates_against_home_schema(): void
    {
        $tenant = $this->tenant();
        $this->layout($tenant, ['layout_data' => self::LEGACY_BLOCKS]);

        $response = $this->home($tenant)->assertOk();

        $this->assertMatchesHomeSchema($response->json());
        $this->assertSame(2, $response->json('version'));
        $this->assertSame(Theme::where('key', 'fashion')->first()->toContract(), $response->json('theme'));
        $this->assertSame(
            ['hero', 'shop_by_category', 'product_rail', 'product_rail', 'promo_banner', 'promo_banner'],
            array_column($response->json('sections'), 'type'),
        );
    }

    public function test_stored_fixture_sections_are_returned_as_in_the_contract_fixture(): void
    {
        // Times inside the scheduled promos of each fixture
        foreach (['fashion' => '2026-11-28 12:00:00', 'grocery' => '2027-02-10 12:00:00'] as $theme => $now) {
            $this->travelTo($now);
            $fixture = self::fixture("{$theme}-default");
            $tenant = $this->tenant($theme);
            $this->layout($tenant, ['layout_data' => [], 'sections' => $fixture['sections']]);

            $response = $this->home($tenant)->assertOk();

            $this->assertMatchesHomeSchema($response->json());
            $this->assertSame($fixture, $response->json());
        }
    }

    public function test_hidden_out_of_schedule_disallowed_and_over_cap_sections_are_excluded(): void
    {
        $tenant = $this->tenant();
        $now = now();
        $iso = fn ($date) => $date->utc()->format('Y-m-d\TH:i:s\Z');

        $this->layout($tenant, ['layout_data' => [], 'sections' => [
            $this->section('shown'),
            $this->section('hidden', overrides: ['visible' => false]),
            $this->section('future', overrides: ['schedule' => ['starts_at' => $iso($now->copy()->addDay()), 'ends_at' => null]]),
            $this->section('expired', overrides: ['schedule' => ['starts_at' => null, 'ends_at' => $iso($now->copy()->subMinute())]]),
            $this->section('running', overrides: ['schedule' => ['starts_at' => $iso($now->copy()->subDay()), 'ends_at' => $iso($now->copy()->addDay())]]),
            $this->section('unknown_type', 'video', ['props' => ['url' => 'https://x.test/v.mp4']]),
            $this->section('hero_1', 'hero', ['props' => ['slides' => [['image' => ['url' => 'https://x.test/1.jpg', 'ratio' => 'hero']]]]]),
            $this->section('hero_2', 'hero', ['props' => ['slides' => [['image' => ['url' => 'https://x.test/2.jpg', 'ratio' => 'hero']]]]]),
        ]]);

        $response = $this->home($tenant)->assertOk();

        $this->assertMatchesHomeSchema($response->json());
        $this->assertSame(['shown', 'running', 'hero_1'], array_column($response->json('sections'), 'id'));
    }

    public function test_migrated_layout_with_several_banners_shows_every_banner(): void
    {
        $tenant = $this->tenant();
        $banner = fn (string $name) => ['type' => 'banner', 'data' => ['image_url' => "home-layout/{$name}.jpg"]];
        $this->layout($tenant, ['layout_data' => [
            $banner('a'), $banner('b'), $banner('c'),
            ['type' => 'new_releases', 'data' => []],
            $banner('d'),
        ]]);

        $response = $this->home($tenant)->assertOk();

        $this->assertMatchesHomeSchema($response->json());
        $this->assertSame(['hero', 'product_rail', 'promo_banner'], array_column($response->json('sections'), 'type'));
        $this->assertCount(3, $response->json('sections.0.props.slides'));
    }

    public function test_section_dropped_by_a_theme_cap_is_logged_once_per_cache_generation(): void
    {
        Log::spy();
        $tenant = $this->tenant('grocery');
        $category = fn (string $id) => $this->section($id, 'shop_by_category', ['props' => ['items' => [
            ['link' => ['type' => 'category', 'value' => 'gid://shopify/Collection/1'], 'title' => ['en' => 'Fruit', 'ar' => null]],
        ]]]);
        $layout = $this->layout($tenant, ['layout_data' => [], 'sections' => [$category('cats_1'), $category('cats_2'), $category('cats_3')]]);

        $this->assertSame(['cats_1', 'cats_2'], array_column($this->home($tenant)->json('sections'), 'id'));
        $this->home($tenant);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => $context['tenant_id'] === $tenant->id
                && $context['home_tab_id'] === $layout->id
                && $context['section_id'] === 'cats_3'
                && str_contains($context['reason'], 'grocery'));

        $layout->update(['name' => 'Renamed']);
        $this->home($tenant);

        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_grocery_serves_tile_rail_and_banner_grid_with_their_v1_1_props(): void
    {
        $grocery = self::fixture('grocery-default');
        $byType = fn (string $type) => collect($grocery['sections'])->firstWhere('type', $type);
        $sections = [
            $byType('tile_rail'),
            $byType('banner_grid'),
            ...collect($grocery['sections'])->whereIn('id', ['sec_hero_offers', 'sec_rail_deals', 'sec_categories'])->values()->all(),
        ];
        $tenant = $this->tenant('grocery');
        $this->layout($tenant, ['layout_data' => [], 'sections' => $sections]);

        $response = $this->home($tenant)->assertOk();

        $this->assertMatchesHomeSchema($response->json());
        $this->assertSame($sections, $response->json('sections'));
        $this->assertSame('peek', $response->json('sections.4.props.style'));
        $this->assertSame('2027-02-28T20:00:00Z', $response->json('sections.3.props.countdown_ends_at'));
        $this->assertSame('sale_surface', $response->json('sections.3.props.background'));
        $this->assertSame(['grid', 4, true], [
            $response->json('sections.2.props.layout'),
            $response->json('sections.2.props.columns'),
            $response->json('sections.2.props.show_view_all'),
        ]);
        $this->assertSame('#FFECEC', $response->json('theme.tokens.colors.sale_surface'));
        $this->assertSame(['x' => 0, 'y' => -4, 'blur' => 7, 'spread' => -1, 'color' => '#6363630A'], $response->json('theme.tokens.elevation.bar'));
    }

    public function test_new_section_types_follow_the_theme_caps_and_are_hidden_on_fashion(): void
    {
        $grocery = self::fixture('grocery-default');
        $tiles = collect($grocery['sections'])->firstWhere('type', 'tile_rail');
        $grid = collect($grocery['sections'])->firstWhere('type', 'banner_grid');
        $copies = fn (array $section, string $prefix, int $count) => array_map(fn (int $i) => [...$section, 'id' => "{$prefix}_{$i}"], range(1, $count));
        $sections = [...$copies($tiles, 'tiles', 4), ...$copies($grid, 'grid', 5), $this->section('rail')];

        $groceryTenant = $this->tenant('grocery');
        $this->layout($groceryTenant, ['layout_data' => [], 'sections' => $sections]);
        $fashionTenant = $this->tenant('fashion');
        $this->layout($fashionTenant, ['layout_data' => [], 'sections' => $sections]);

        $this->assertSame(
            ['tiles_1', 'tiles_2', 'tiles_3', 'grid_1', 'grid_2', 'grid_3', 'grid_4', 'rail'],
            array_column($this->home($groceryTenant)->json('sections'), 'id'),
        );
        // Fashion does not allow the v1.1 types (yet), so its shoppers only get the rail.
        $this->assertSame(['rail'], array_column($this->home($fashionTenant)->json('sections'), 'id'));
    }

    public function test_unknown_category_handles_share_the_default_cache_entry(): void
    {
        $tenant = $this->tenant();
        $this->layout($tenant, ['layout_data' => [], 'sections' => [$this->section('default_rail')]]);
        $women = $this->layout($tenant, [
            'is_default' => false,
            'category_handle' => 'women',
            'name' => 'Women',
            'layout_data' => [],
            'sections' => [$this->section('women_rail')],
        ]);

        $this->home($tenant, '?category='.str_repeat('x', 500));
        $this->assertTrue(Cache::has(HomeTabCache::key($tenant->id, 'v2')));
        $this->assertNull(HomeTabCache::categoryTabId($tenant->id, str_repeat('x', 500)));

        $this->home($tenant, '?category=women');
        $this->assertSame($women->id, HomeTabCache::categoryTabId($tenant->id, 'women'));
        $this->assertTrue(Cache::has(HomeTabCache::key($tenant->id, 'v2', $women->id)));
    }

    public function test_cache_is_invalidated_only_after_the_transaction_commits(): void
    {
        $tenant = $this->tenant();
        $layout = $this->layout($tenant, ['layout_data' => [], 'sections' => [$this->section('before')]]);
        $key = HomeTabCache::key($tenant->id, 'v2');

        DB::transaction(function () use ($layout, $key): void {
            $layout->update(['sections' => [$this->section('after')]]);

            $this->assertSame($key, HomeTabCache::key($layout->tenant_id, 'v2'));
        });

        $this->assertNotSame($key, $key = HomeTabCache::key($tenant->id, 'v2'));

        DB::beginTransaction();
        $layout->update(['sections' => [$this->section('rolled_back')]]);
        $tenant->update(['theme_id' => Theme::where('key', 'grocery')->value('id')]);
        DB::rollBack();

        $this->assertSame($key, HomeTabCache::key($tenant->id, 'v2'));
    }

    public function test_category_layout_is_used_and_unknown_category_falls_back_to_default(): void
    {
        $tenant = $this->tenant();
        $this->layout($tenant, ['layout_data' => [], 'sections' => [$this->section('default_rail')]]);
        $this->layout($tenant, [
            'is_default' => false,
            'category_handle' => 'women',
            'name' => 'Women',
            'layout_data' => [],
            'sections' => [$this->section('women_rail')],
        ]);

        $this->assertSame('women_rail', $this->home($tenant, '?category=women')->json('sections.0.id'));
        $this->assertSame('default_rail', $this->home($tenant, '?category=men')->json('sections.0.id'));
        $this->assertSame('default_rail', $this->home($tenant)->json('sections.0.id'));
    }

    public function test_tenant_without_layout_gets_theme_and_no_sections(): void
    {
        $tenant = $this->tenant('grocery');

        $response = $this->home($tenant)->assertOk();

        $this->assertMatchesHomeSchema($response->json());
        $this->assertSame('grocery', $response->json('theme.key'));
        $this->assertSame([], $response->json('sections'));
    }

    public function test_missing_tenant_returns_404(): void
    {
        $this->getJson('/api/v1/home')->assertNotFound()->assertJson(['ok' => false]);
    }

    public function test_editing_a_layout_only_invalidates_that_tenants_cache(): void
    {
        $edited = $this->tenant();
        $other = $this->tenant();
        $editedLayout = $this->layout($edited, ['layout_data' => [], 'sections' => [$this->section('before')]]);
        $this->layout($other, ['layout_data' => [], 'sections' => [$this->section('other')]]);

        Cache::put('unrelated:key', 'kept', 600);
        $this->home($edited);
        $this->home($other);
        $this->getJson('/api/v1/home-layout', ['X-App-Key' => $other->app_key]);

        $otherV2Key = HomeTabCache::key($other->id, 'v2');
        $otherV1Key = HomeTabCache::key($other->id, 'v1');
        $editedKey = HomeTabCache::key($edited->id, 'v2');
        $this->assertTrue(Cache::has($otherV2Key));
        $this->assertTrue(Cache::has($otherV1Key));

        $editedLayout->update(['sections' => [$this->section('after')]]);

        $this->assertNotSame($editedKey, HomeTabCache::key($edited->id, 'v2'));
        $this->assertSame('after', $this->home($edited)->json('sections.0.id'));
        $this->assertSame($otherV2Key, HomeTabCache::key($other->id, 'v2'));
        $this->assertTrue(Cache::has($otherV2Key));
        $this->assertTrue(Cache::has($otherV1Key));
        $this->assertSame('kept', Cache::get('unrelated:key'));
    }

    public function test_changing_a_tenants_theme_invalidates_its_home(): void
    {
        $tenant = $this->tenant();
        $this->assertSame('fashion', $this->home($tenant)->json('theme.key'));

        $tenant->update(['theme_id' => Theme::where('key', 'grocery')->value('id')]);

        $this->assertSame('grocery', $this->home($tenant)->json('theme.key'));
    }

    public function test_legacy_home_layout_endpoint_keeps_its_shape(): void
    {
        $tenant = $this->tenant();
        $layout = $this->layout($tenant, ['layout_data' => self::LEGACY_BLOCKS]);
        $this->layout($tenant, [
            'is_default' => false,
            'category_handle' => 'women',
            'name' => 'Women',
            'layout_data' => [['type' => 'new_releases', 'data' => ['title' => 'Women new', 'limit' => 3]]],
        ]);

        $response = $this->getJson('/api/v1/home-layout', ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertSame(['ok', 'layout'], array_keys($response->json()));
        $this->assertTrue($response->json('ok'));
        $this->assertSame($layout->fresh()->layout_data, $response->json('layout'));
        $this->assertSame('Women new', $this->getJson('/api/v1/home-layout?id=women', ['X-App-Key' => $tenant->app_key])->json('layout.0.data.title'));

        $layout->update(['layout_data' => [['type' => 'new_releases', 'data' => ['title' => 'Edited', 'limit' => 3]]]]);

        $this->assertSame('Edited', $this->getJson('/api/v1/home-layout', ['X-App-Key' => $tenant->app_key])->json('layout.0.data.title'));
    }
}
