<?php

namespace Tests\Feature;

use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomePreview;
use App\Services\Home\HomeTabCache;
use App\Services\Welcome\WelcomeScreens;
use App\Support\StoredImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Card 3.19: uploaded images are stored as disk paths and get their full address when served.
 */
class ImagePathsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_11_100000_store_uploaded_images_as_paths.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->useHost('https://portal.example.com');

        foreach (['home-screen/1/hero.jpg', 'home-screen/1/promo.jpg', 'welcome-screens/1/hello.jpg', 'app-settings/logo.png'] as $file) {
            Storage::disk('public')->put($file, 'img');
        }
    }

    private function useHost(string $host): void
    {
        config(['app.url' => $host, 'filesystems.disks.public.url' => "{$host}/storage"]);
        Storage::fake('public', ['url' => "{$host}/storage"]);
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'name' => 'Client '.uniqid(),
            'status' => 'active',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            'languages' => [['code' => 'en', 'name' => 'English']],
            'default_language' => 'en',
        ]);
    }

    private function tab(Tenant $tenant, array $sections): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
        ]);
    }

    private static function hero(string $url): array
    {
        return ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => [
            'slides' => [['image' => ['url' => $url, 'ratio' => 'hero'], 'title' => ['en' => 'New in']]],
        ]];
    }

    private static function promo(string $url): array
    {
        return ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
            'image' => ['url' => $url, 'ratio' => 'banner'],
        ]];
    }

    private static function welcome(string $url): array
    {
        return ['version' => 1, 'enabled' => true, 'preset' => 'single_hero', 'screens' => [[
            'image' => ['url' => $url, 'ratio' => 'welcome'],
            'title' => ['en' => 'Welcome'],
            'text' => ['en' => 'Hello'],
            'button_label' => ['en' => 'Start'],
        ]]];
    }

    private function home(Tenant $tenant): array
    {
        return $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk()->json();
    }

    // ---------- Served addresses ----------

    public function test_stored_paths_are_served_with_the_current_address(): void
    {
        $tenant = $this->tenant();
        $this->tab($tenant, [self::hero('home-screen/1/hero.jpg'), self::promo('https://cdn.shopify.com/s/files/promo.jpg')]);
        $tenant->forceFill(['welcome_screens' => self::welcome('welcome-screens/1/hello.jpg')])->save();
        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['basic' => ['logo' => 'app-settings/logo.png']]]);

        $home = $this->home($tenant);
        $this->assertSame('https://portal.example.com/storage/home-screen/1/hero.jpg', $home['sections'][0]['props']['slides'][0]['image']['url']);
        $this->assertSame('https://cdn.shopify.com/s/files/promo.jpg', $home['sections'][1]['props']['image']['url']);
        $this->assertSame('https://portal.example.com/storage/welcome-screens/1/hello.jpg', $this->getJson('/api/v1/welcome', ['X-App-Key' => $tenant->app_key])->json('screens.0.image.url'));
        $this->assertSame('https://portal.example.com/storage/app-settings/logo.png', $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->json('config.basic.logo'));

        // A new domain: nothing stored changes, every address follows.
        $this->useHost('https://shop.yottocode.com');
        Storage::disk('public')->put('home-screen/1/hero.jpg', 'img');
        Storage::disk('public')->put('welcome-screens/1/hello.jpg', 'img');
        Storage::disk('public')->put('app-settings/logo.png', 'img');
        HomeTabCache::forgetTenant($tenant->id);
        WelcomeScreens::forget($tenant->id);

        $this->assertSame('https://shop.yottocode.com/storage/home-screen/1/hero.jpg', $this->home($tenant)['sections'][0]['props']['slides'][0]['image']['url']);
        $this->assertSame('https://shop.yottocode.com/storage/welcome-screens/1/hello.jpg', $this->getJson('/api/v1/welcome', ['X-App-Key' => $tenant->app_key])->json('screens.0.image.url'));
        $this->assertSame('https://shop.yottocode.com/storage/app-settings/logo.png', $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->json('config.basic.logo'));
    }

    // ---------- Missing files ----------

    public function test_a_section_whose_required_image_is_missing_is_not_served(): void
    {
        $tenant = $this->tenant();
        $this->tab($tenant, [self::hero('home-screen/1/gone.jpg'), self::promo('home-screen/1/promo.jpg')]);

        $sections = $this->home($tenant)['sections'];

        $this->assertSame(['sec_promo'], array_column($sections, 'id'));
    }

    public function test_a_missing_optional_image_is_left_out_and_the_section_kept(): void
    {
        $tenant = $this->tenant();
        $this->tab($tenant, [['id' => 'sec_cats', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => [
            'items' => [
                ['title' => ['en' => 'Women'], 'link' => ['type' => 'collection', 'value' => 'women'], 'image' => ['url' => 'home-screen/1/gone.jpg', 'ratio' => 'tile']],
                ['title' => ['en' => 'Men'], 'link' => ['type' => 'collection', 'value' => 'men'], 'image' => ['url' => 'home-screen/1/promo.jpg', 'ratio' => 'tile']],
            ],
        ]]]);

        $items = $this->home($tenant)['sections'][0]['props']['items'];

        $this->assertArrayNotHasKey('image', $items[0]);
        $this->assertSame('https://portal.example.com/storage/home-screen/1/promo.jpg', $items[1]['image']['url']);
    }

    public function test_welcome_screens_missing_a_required_image_are_not_served(): void
    {
        $tenant = $this->tenant();
        $tenant->forceFill(['welcome_screens' => self::welcome('welcome-screens/1/gone.jpg')])->save();

        $response = $this->getJson('/api/v1/welcome', ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertFalse($response->json('enabled'));
        $this->assertNull($response->json('preset'));
    }

    public function test_a_missing_logo_is_sent_as_null(): void
    {
        $tenant = $this->tenant();
        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['basic' => ['app_name' => 'Acme', 'logo' => 'app-settings/gone.png']]]);

        $basic = $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->json('config.basic');

        $this->assertSame(['app_name' => 'Acme', 'logo' => null], $basic);
    }

    public function test_the_preview_shows_a_placeholder_for_a_missing_file(): void
    {
        $this->assertNull(HomePreview::image(['url' => 'home-screen/1/gone.jpg', 'ratio' => 'hero']));
        $this->assertNull(HomePreview::image('https://old-tunnel.sharedwithexpose.com/storage/home-screen/1/gone.jpg'));
        $this->assertSame('/storage/home-screen/1/hero.jpg', HomePreview::image(['url' => 'home-screen/1/hero.jpg', 'ratio' => 'hero']));
        $this->assertSame('/storage/home-screen/1/hero.jpg', HomePreview::image('https://old-tunnel.sharedwithexpose.com/storage/home-screen/1/hero.jpg'));
        $this->assertSame('https://cdn.shopify.com/a.jpg', HomePreview::image('https://cdn.shopify.com/a.jpg'));

        $preview = app(HomePreview::class)->build($this->tenant(), [self::hero('home-screen/1/gone.jpg'), self::promo('home-screen/1/promo.jpg')]);

        $this->assertNull($preview['sections'][0]['data']['slides'][0]['image']);
        $this->assertSame('/storage/home-screen/1/promo.jpg', $preview['sections'][1]['data']['image']);
    }

    // ---------- Migration ----------

    public function test_migration_turns_our_storage_addresses_into_paths_on_any_host(): void
    {
        $tenant = $this->tenant();
        $published = [
            self::hero('https://jsiqk5da9k.sharedwithexpose.com/storage/home-layout/01KPAXXHGY89MBRGH7SVXPN7YJ.jpg'),
            self::promo('https://cdn.shopify.com/s/files/1/0001/storage/promo.jpg'),
        ];
        $draft = [
            self::hero('https://store-portal.test/storage/home-screen/1/hero.jpg'),
            self::promo('https://portal.yottocode.com/storage/home-screen/1/promo.jpg'),
        ];
        $tab = $this->tab($tenant, $published);
        $tab->forceFill(['draft_sections' => $draft])->save();
        $tenant->forceFill([
            'welcome_screens' => self::welcome('http://localhost/storage/welcome-screens/1/hello.jpg'),
            'welcome_screens_draft' => self::welcome('https://images.example.com/storage/external.jpg'),
        ])->save();
        $config = AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => [
            'basic' => ['app_name' => 'Acme', 'logo' => 'https://abc.sharedwithexpose.com/storage/app-settings/logo.png'],
            'ecommerce' => ['payment_options_image' => 'app-settings/payment-options/cards.png'],
        ]]);
        $preset = Preset::create(['name' => 'Spring', 'preview_image' => 'https://store-portal.test/storage/templates/previews/spring.png', 'layout_json' => '[]']);

        Cache::put(HomeTabCache::key($tenant->id, 'v2'), ['stale' => true], 300);
        Cache::put(WelcomeScreens::cacheKey($tenant->id), ['stale' => true], 300);

        (require database_path(self::MIGRATION))->up();

        $tab->refresh();
        $this->assertSame('home-layout/01KPAXXHGY89MBRGH7SVXPN7YJ.jpg', $tab->sections[0]['props']['slides'][0]['image']['url']);
        $this->assertSame(['url' => 'https://cdn.shopify.com/s/files/1/0001/storage/promo.jpg', 'ratio' => 'banner'], $tab->sections[1]['props']['image']);
        $this->assertSame('home-screen/1/hero.jpg', $tab->draft_sections[0]['props']['slides'][0]['image']['url']);
        $this->assertSame(['url' => 'home-screen/1/promo.jpg', 'ratio' => 'banner'], $tab->draft_sections[1]['props']['image']);
        $this->assertSame(['New in'], array_values($tab->sections[0]['props']['slides'][0]['title']));

        $tenant->refresh();
        $this->assertSame('welcome-screens/1/hello.jpg', $tenant->welcome_screens['screens'][0]['image']['url']);
        $this->assertSame('https://images.example.com/storage/external.jpg', $tenant->welcome_screens_draft['screens'][0]['image']['url'], 'Outside hosts keep their address unless the folder is one of ours.');
        $this->assertSame('app-settings/logo.png', $config->refresh()->config['basic']['logo']);
        $this->assertSame('app-settings/payment-options/cards.png', $config->config['ecommerce']['payment_options_image']);
        $this->assertSame('templates/previews/spring.png', $preset->refresh()->preview_image);

        $this->assertNull(Cache::get(HomeTabCache::key($tenant->id, 'v2')));
        $this->assertFalse(Cache::has(WelcomeScreens::cacheKey($tenant->id)));

        // Running it again changes nothing.
        $before = [$tab->getRawOriginal('sections'), $tab->getRawOriginal('draft_sections'), $tenant->getRawOriginal('welcome_screens'), $config->getRawOriginal('config'), $preset->preview_image];
        (require database_path(self::MIGRATION))->up();
        $after = [$tab->refresh()->getRawOriginal('sections'), $tab->getRawOriginal('draft_sections'), $tenant->refresh()->getRawOriginal('welcome_screens'), $config->refresh()->getRawOriginal('config'), $preset->refresh()->preview_image];
        $this->assertSame($before, $after);
    }

    public function test_to_path_keeps_outside_urls_and_paths(): void
    {
        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('home-screen/1/a.jpg'));
        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('/storage/home-screen/1/a.jpg'));
        $this->assertSame('home-screen/1/hero.jpg', StoredImage::toPath('https://anything.example/storage/home-screen/1/hero.jpg'));
        $this->assertSame('https://cdn.shopify.com/s/files/1/a.jpg', StoredImage::toPath('https://cdn.shopify.com/s/files/1/a.jpg'));
        $this->assertSame('https://images.example.com/storage/b.jpg', StoredImage::toPath('https://images.example.com/storage/b.jpg'));

        // Our own addresses with a query or fragment, or under a sub-path.
        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('https://anything.example/storage/home-screen/1/a.jpg?v=2'));
        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('https://anything.example/storage/home-screen/1/a.jpg#top'));
        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('https://anything.example/portal/storage/home-screen/1/a.jpg'));
    }

    public function test_to_path_never_throws_on_traversal(): void
    {
        foreach ([
            'https://x.com/storage/../../etc/passwd',
            'https://x.com/storage/home-screen/../../etc/passwd',
            'https://x.com/storage/%2e%2e/%2e%2e/etc/passwd',
            '/storage/../.env',
        ] as $value) {
            $this->assertSame($value, StoredImage::toPath($value), $value);
        }

        $tenant = $this->tenant();
        $tab = $this->tab($tenant, [self::promo('https://x.com/storage/../../etc/passwd')]);

        (require database_path(self::MIGRATION))->up();

        $this->assertSame('https://x.com/storage/../../etc/passwd', $tab->refresh()->sections[0]['props']['image']['url']);
    }
}
