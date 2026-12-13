<?php

namespace Tests\Feature;

use App\Models\AppConfiguration;
use App\Models\CardBrand;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Support\StoredImage;
use Illuminate\Cache\RedisStore;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 4.3: cache, queue and locks on Redis, scheduled tasks on one server, and the public disk on
 * S3-compatible storage (Cloudflare R2), each switched on by config only.
 */
class LaunchInfrastructureTest extends TestCase
{
    use RefreshDatabase;

    private const R2 = [
        'PUBLIC_DISK_DRIVER' => 's3',
        'AWS_ACCESS_KEY_ID' => 'key',
        'AWS_SECRET_ACCESS_KEY' => 'secret',
        'AWS_DEFAULT_REGION' => 'auto',
        'AWS_BUCKET' => 'yottocode-media',
        'AWS_ENDPOINT' => 'https://account.r2.cloudflarestorage.com',
        'AWS_URL' => 'https://media.example.com',
        'AWS_USE_PATH_STYLE_ENDPOINT' => 'true',
    ];

    /** A config file read with these environment values (null unsets one). */
    private function configWith(string $file, array $env): array
    {
        $previous = [];

        foreach ($env as $name => $value) {
            $previous[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            $this->setEnv($name, $value);
        }

        try {
            return require config_path($file);
        } finally {
            foreach ($previous as $name => [$server, $envValue, $putenv]) {
                $this->setEnv($name, $server ?? $envValue ?? ($putenv === false ? null : $putenv));
            }
        }
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            return;
        }

        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv("{$name}={$value}");
    }

    private function useR2(): void
    {
        config(['filesystems.disks.public' => $this->configWith('filesystems.php', self::R2)['disks']['public']]);
        Storage::forgetDisk('public');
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

    // ---------- Defaults ----------

    public function test_defaults_stay_database_and_the_local_disk(): void
    {
        $this->assertSame('database', $this->configWith('cache.php', ['CACHE_STORE' => null])['default']);
        $this->assertSame('database', $this->configWith('queue.php', ['QUEUE_CONNECTION' => null])['default']);

        $public = $this->configWith('filesystems.php', ['PUBLIC_DISK_DRIVER' => null])['disks']['public'];
        $this->assertSame('local', $public['driver']);
        $this->assertSame(storage_path('app/public'), $public['root']);
    }

    // ---------- Scheduler ----------

    public function test_every_scheduled_task_runs_on_one_server(): void
    {
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertTrue($event->onOneServer, $event->command.' must run onOneServer()');
        }

        $expire = collect($events)->first(fn ($event) => str_contains((string) $event->command, 'checkout:expire-sessions'));
        $this->assertNotNull($expire);
        $this->assertSame('*/5 * * * *', $expire->expression);
        $this->assertTrue($expire->withoutOverlapping);
    }

    // ---------- Redis ----------

    public function test_redis_settings_resolve_to_redis_cache_queue_and_locks(): void
    {
        $this->assertSame('redis', $this->configWith('cache.php', ['CACHE_STORE' => 'redis'])['default']);
        $this->assertSame('redis', $this->configWith('queue.php', ['QUEUE_CONNECTION' => 'redis'])['default']);

        $cache = $this->configWith('cache.php', ['CACHE_STORE' => 'redis'])['stores']['redis'];
        $this->assertSame('cache', $cache['connection']);
        $this->assertSame('default', $cache['lock_connection']);

        config(['cache.default' => 'redis', 'queue.default' => 'redis']);

        $this->assertInstanceOf(RedisStore::class, Cache::store()->getStore());
        $this->assertInstanceOf(RedisQueue::class, Queue::connection());
    }

    public static function lockStores(): array
    {
        return ['database' => ['database'], 'redis' => ['redis']];
    }

    #[DataProvider('lockStores')]
    public function test_locks_scheduler_mutex_and_queue_work_on_the_store(string $store): void
    {
        if ($store === 'redis') {
            $this->useLiveRedis();
        }

        config(['cache.default' => $store, 'queue.default' => $store]);
        $key = 'test:'.Str::uuid();

        $lock = Cache::lock("{$key}:lock", 10);
        $this->assertTrue($lock->get());
        $this->assertFalse(Cache::lock("{$key}:lock", 10)->get());
        $lock->release();
        $this->assertTrue(Cache::lock("{$key}:lock", 10)->get());
        Cache::lock("{$key}:lock")->forceRelease();

        Cache::put("{$key}:value", 'one', 60);
        $this->assertSame('one', Cache::get("{$key}:value"));
        Cache::forget("{$key}:value");

        $event = app(Schedule::class)->command('checkout:expire-sessions')->onOneServer();
        $mutex = app(CacheSchedulingMutex::class);
        $time = now();
        $this->assertTrue($mutex->create($event, $time));
        $this->assertFalse($mutex->create($event, $time));
        Cache::forget($event->mutexName().$time->format('Hi'));

        $queue = Queue::connection();
        $name = "{$key}:queue";
        $queue->pushRaw('{"job":"test"}', $name);
        $this->assertSame(1, $queue->size($name));
        $queue->clear($name);
    }

    private function useLiveRedis(): void
    {
        $host = (string) config('database.redis.default.host');
        $port = (int) config('database.redis.default.port');
        $socket = @fsockopen($host, $port, $errno, $error, 0.5);

        if ($socket === false) {
            $this->markTestSkipped("No Redis server at {$host}:{$port}.");
        }

        fclose($socket);

        if (config('database.redis.client') === 'phpredis' && ! extension_loaded('redis')) {
            $this->markTestSkipped('The PHP redis extension is not loaded.');
        }

        config(['database.redis.options.prefix' => 'yottocode-test-'.Str::random(8).':']);
    }

    // ---------- Public disk ----------

    public function test_the_local_public_disk_serves_images_under_storage(): void
    {
        config(['app.url' => 'https://portal.example.com', 'filesystems.disks.public' => $this->configWith('filesystems.php', ['PUBLIC_DISK_DRIVER' => null, 'APP_URL' => 'https://portal.example.com'])['disks']['public']]);
        Storage::forgetDisk('public');

        $this->assertSame('https://portal.example.com/storage/', StoredImage::base());
        $this->assertSame('/storage/', StoredImage::base(relative: true));
        $this->assertSame('https://portal.example.com/storage/home-screen/1/a.jpg', StoredImage::url('home-screen/1/a.jpg'));
        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('https://portal.example.com/storage/home-screen/1/a.jpg'));
        $this->assertSame('https://portal.example.com/storage/card-brands/visa.png', (new CardBrand(['image' => 'card-brands/visa.png']))->image_url);
    }

    public function test_the_public_disk_points_at_r2_by_config_only(): void
    {
        $this->useR2();

        $this->assertInstanceOf(AwsS3V3Adapter::class, Storage::disk('public')->getAdapter());
        $this->assertSame('https://media.example.com/', StoredImage::base());
        $this->assertSame('https://media.example.com/', StoredImage::base(relative: true));
        $this->assertSame('https://media.example.com/home-screen/1/a.jpg', StoredImage::url('home-screen/1/a.jpg'));
        $this->assertSame('https://media.example.com/home-screen/1/a.jpg', StoredImage::url('home-screen/1/a.jpg', relative: true));
        $this->assertSame('https://cdn.shopify.com/s/files/a.jpg', StoredImage::url('https://cdn.shopify.com/s/files/a.jpg'));
    }

    public function test_addresses_on_the_bucket_are_stored_as_paths(): void
    {
        $this->useR2();

        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('https://media.example.com/home-screen/1/a.jpg'));
        $this->assertSame('logos/7/a.png', StoredImage::toPath('https://media.example.com/logos/7/a.png?v=2'));
        $this->assertSame('home-screen/1/a b.jpg', StoredImage::toPath('https://media.example.com/home-screen/1/a%20b.jpg'));
        // Old local addresses are still ours.
        $this->assertSame('home-screen/1/a.jpg', StoredImage::toPath('https://portal.example.com/storage/home-screen/1/a.jpg'));

        foreach (['https://media.example.com/../.env', 'https://media.example.com/home-screen//a.jpg', 'https://media.example.com/', 'https://media.example.com.evil.com/a.jpg'] as $value) {
            $this->assertSame($value, StoredImage::toPath($value), $value);
        }
    }

    public function test_the_api_and_portal_serve_images_from_the_bucket_address(): void
    {
        config(['app.url' => 'https://portal.example.com', 'filesystems.disks.public.url' => 'https://media.example.com']);
        Storage::fake('public', ['url' => 'https://media.example.com']);
        Storage::disk('public')->put('home-screen/1/hero.jpg', 'img');
        Storage::disk('public')->put('app-settings/logo.png', 'img');

        $tenant = $this->tenant();
        HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => [['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => [
                'slides' => [['image' => ['url' => 'home-screen/1/hero.jpg', 'ratio' => 'hero'], 'title' => ['en' => 'New in']]],
            ]]],
            'sections_source' => HomeTab::SOURCE_V2,
        ]);
        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['basic' => ['logo' => 'app-settings/logo.png']]]);

        $this->assertSame(
            'https://media.example.com/home-screen/1/hero.jpg',
            $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk()->json('sections.0.props.slides.0.image.url'),
        );
        $this->assertSame(
            'https://media.example.com/app-settings/logo.png',
            $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->json('config.basic.logo'),
        );

        $brand = new CardBrand(['image' => 'card-brands/visa.png']);
        $this->assertSame('https://media.example.com/card-brands/visa.png', $brand->image_url);
        $this->assertSame('https://cdn.example.com/visa.png', (new CardBrand(['image' => 'https://cdn.example.com/visa.png']))->image_url);
    }
}
