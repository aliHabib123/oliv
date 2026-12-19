<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\CheckoutOptions;
use App\Filament\Pages\Settings\StoreDetails;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * /v1/app-config must answer byte-for-byte the same across card 2.3, which split the App Settings
 * page into Branding, Store details and Checkout options. The JSON under
 * tests/Fixtures/app-config-snapshot was recorded on 2788904 (before the split):
 *  - stored.json: a config row written directly (what onboarding and older saves left behind);
 *  - portal.json: the same input saved through the old single App Settings page.
 * Here portal.json is produced by saving that input through the three new pages instead.
 * Card 8.7 re-recorded portal.json on purpose: Store details no longer writes basic.use_multiple_home_layouts
 * and basic.show_level_0_tabs (the Top-level categories question, tenants.home_layout_mode, replaced them; the
 * app never read them). Values clients already saved are kept as they were (stored.json unchanged).
 *
 * Re-record only on purpose: UPDATE_SNAPSHOTS=1 php artisan test --filter AppConfigApiSnapshotTest
 */
class AppConfigApiSnapshotTest extends TestCase
{
    use RefreshDatabase;

    /** Every field of the old App Settings form, keyed by its form path. */
    public const INPUT = [
        'basic.app_name' => 'My Store',
        'basic.logo' => 'app-settings/logo.png',
        'basic.primary_color' => '#112233',
        'basic.secondary_color' => '#ddeeff',
        'basic.show_brands' => false,
        'basic.use_multiple_home_layouts' => true,
        'basic.show_level_0_tabs' => true,
        'basic.show_category_selection_screen' => false,
        'contact.email' => 'hello@store.test',
        'contact.phone' => '+971500000000',
        'contact.address' => '1 Market St, Dubai',
        'social_media.facebook' => 'https://facebook.com/store',
        'social_media.instagram' => 'https://instagram.com/store',
        'social_media.twitter' => 'https://twitter.com/store',
        'social_media.tiktok' => 'https://tiktok.com/@store',
        'static_pages.privacy_policy' => 'https://store.test/privacy',
        'static_pages.return_policy' => 'https://store.test/returns',
        'static_pages.shipping_policy' => 'https://store.test/shipping',
        'static_pages.payment_policy' => 'https://store.test/payment',
        'static_pages.about_us' => 'https://store.test/about',
        'ecommerce.shipping_promise' => 'Free shipping over AED 200',
        'ecommerce.payment_options_image' => 'app-settings/payment-options/cards.png',
        'ecommerce.tabby_enabled' => true,
        'ecommerce.tabby_text' => 'Split in 4',
        'ecommerce.tamara_enabled' => false,
        'ecommerce.tamara_text' => 'Pay in 3',
        'addons.whatsapp_chat_number' => '+971500000001',
    ];

    /** Upload fields hold a [key => path] list in the form; everything else is the value itself. */
    public static function formValue(string $field): mixed
    {
        return in_array($field, ['basic.logo', 'ecommerce.payment_options_image'], true)
            ? ['existing' => self::INPUT[$field]]
            : self::INPUT[$field];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::preventStrayRequests();
        Http::fake();

        // Upload URLs are built from the root URL; pin it so the local .env doesn't leak in.
        URL::forceRootUrl('https://app.test');
        Storage::fake('public');
        Storage::disk('public')->put('app-settings/logo.png', 'png');
        Storage::disk('public')->put('app-settings/payment-options/cards.png', 'png');

        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);
    }

    private function client(string $appKey): Tenant
    {
        DB::table('tenants')->insert(['name' => 'Store', 'status' => 'active', 'app_key' => $appKey, 'created_at' => now(), 'updated_at' => now()]);

        return Tenant::where('app_key', $appKey)->sole();
    }

    /** Card M3.1 fields, by form path, for the test that fills them. */
    private const M31_INPUT = [
        'checkout.minimum_order_amount' => '60',
        'checkout.free_delivery_threshold' => '150',
        'store.delivery_eta_text.en' => 'Delivery in 60 minutes',
        'store.delivery_eta_text.ar' => 'التوصيل خلال 60 دقيقة',
    ];

    /**
     * @param  array<string, mixed>  $extra  form path => value for fields added after the split
     */
    private function saveThroughPortal(Tenant $tenant, array $extra = []): void
    {
        $user = User::create(['tenant_id' => $tenant->id, 'name' => 'Owner', 'email' => "owner{$tenant->id}@store.test", 'password' => 'secret']);
        $user->assignRole('owner');
        $this->actingAs($user);

        foreach ([Branding::class, StoreDetails::class, CheckoutOptions::class] as $page) {
            $component = Livewire::test($page);

            // Only the old form's fields: keys added later (card M3.1) stay empty, as for every existing client.
            foreach (array_intersect($page::fields(), array_keys(self::INPUT)) as $field) {
                $component->set("data.{$field}", self::formValue($field));
            }

            foreach ($extra as $path => $value) {
                if (collect($page::fields())->contains(fn (string $field) => $path === $field || str_starts_with($path, "{$field}."))) {
                    $component->set("data.{$path}", $value);
                }
            }

            $component->call('save')->assertHasNoErrors();
        }
    }

    public function test_app_config_matches_the_pre_split_snapshot(): void
    {
        $stored = $this->client('11111111-1111-1111-1111-111111111111');
        DB::table('app_configurations')->insert([
            'tenant_id' => $stored->id,
            'config' => json_encode([
                'basic' => ['app_name' => 'Stored', 'logo' => 'app-settings/logo.png', 'sync_level_0_categories' => true],
                'contact' => ['email' => 'stored@store.test'],
                'categories' => ['collection_ids' => ['gid://shopify/Collection/1']],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $portal = $this->client('22222222-2222-2222-2222-222222222222');
        $this->saveThroughPortal($portal);

        $this->assertMatchesSnapshot('stored', $stored);
        $this->assertMatchesSnapshot('portal', $portal);
    }

    /**
     * Card M3.1 adds checkout.minimum_order_amount, checkout.free_delivery_threshold and
     * store.delivery_eta_text. Filling them adds only those keys: every key the app read
     * before is byte-for-byte the same as in the pre-split snapshot.
     */
    public function test_filling_the_new_settings_adds_keys_and_keeps_every_existing_key(): void
    {
        $portal = $this->client('33333333-3333-3333-3333-333333333333');
        $this->saveThroughPortal($portal, self::M31_INPUT);

        $response = $this->getJson('/api/v1/app-config', ['X-App-Key' => $portal->app_key])->assertOk();
        $payload = $this->withoutServerKeys($response->json());
        $config = $payload['config'];

        $this->assertSame(['currency' => 'AED', 'minimum_order_amount' => 6000, 'free_delivery_threshold' => 15000], $config['checkout']);
        $this->assertSame(['delivery_eta_text' => ['en' => 'Delivery in 60 minutes', 'ar' => 'التوصيل خلال 60 دقيقة']], $config['store']);

        $existing = $payload;
        unset($existing['config']['checkout'], $existing['config']['store']);
        $this->assertSame(['checkout', 'store'], array_slice(array_keys($config), -2), 'New groups come after the existing ones.');
        $this->assertSnapshotJson('portal', $existing);
    }

    /**
     * Card 3.5 adds static_pages.terms_and_conditions, faq and contact_us. Filling them adds only
     * those keys, after the existing links; every other key is as in the pre-split snapshot.
     */
    public function test_filling_the_new_page_links_adds_keys_and_keeps_every_existing_key(): void
    {
        $portal = $this->client('44444444-4444-4444-4444-444444444444');
        $this->saveThroughPortal($portal, [
            'static_pages.terms_and_conditions' => 'https://store.test/terms',
            'static_pages.faq' => 'https://store.test/faq',
            'static_pages.contact_us' => 'https://store.test/contact',
        ]);

        $response = $this->getJson('/api/v1/app-config', ['X-App-Key' => $portal->app_key])->assertOk();
        $payload = $this->withoutServerKeys($response->json());
        $pages = $payload['config']['static_pages'];

        $this->assertSame(['terms_and_conditions', 'faq', 'contact_us'], array_slice(array_keys($pages), -3), 'New links come after the existing ones.');
        $this->assertSame(['https://store.test/terms', 'https://store.test/faq', 'https://store.test/contact'], array_slice(array_values($pages), -3));

        unset($payload['config']['static_pages']['terms_and_conditions'], $payload['config']['static_pages']['faq'], $payload['config']['static_pages']['contact_us']);
        $this->assertSnapshotJson('portal', $payload);
    }

    private function assertMatchesSnapshot(string $name, Tenant $tenant): void
    {
        $response = $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertSnapshotJson($name, $this->withoutServerKeys($response->json()));
    }

    /**
     * Card 3.5 adds server-provided keys after the client's own: checkout.guest_email,
     * checkout.return_urls and theme; card 8.11 adds analytics last. Every other key stays as in the snapshot.
     */
    private function withoutServerKeys(array $payload): array
    {
        $config = $payload['config'];

        $this->assertSame(['guest_email', 'return_urls'], array_slice(array_keys($config['checkout']), -2));
        $this->assertSame(['theme', 'analytics'], array_slice(array_keys($config), -2));
        $this->assertSame(['key', 'colors'], array_keys($config['theme']));
        $this->assertSame(['enabled' => false], $config['analytics']);

        unset($config['checkout']['guest_email'], $config['checkout']['return_urls'], $config['theme'], $config['analytics']);

        if ($config['checkout'] === []) {
            unset($config['checkout']);
        }

        return [...$payload, 'config' => $config];
    }

    private function assertSnapshotJson(string $name, array $payload): void
    {
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $file = dirname(__DIR__)."/Fixtures/app-config-snapshot/{$name}.json";

        if (getenv('UPDATE_SNAPSHOTS')) {
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, $json);
        }

        $this->assertFileExists($file);
        $this->assertSame(file_get_contents($file), $json, "/v1/app-config ({$name}) differs from the snapshot.");
    }
}
