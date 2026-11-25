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

    private function saveThroughPortal(Tenant $tenant): void
    {
        $user = User::create(['tenant_id' => $tenant->id, 'name' => 'Owner', 'email' => 'owner@store.test', 'password' => 'secret']);
        $user->assignRole('owner');
        $this->actingAs($user);

        foreach ([Branding::class, StoreDetails::class, CheckoutOptions::class] as $page) {
            $component = Livewire::test($page);

            foreach ($page::fields() as $field) {
                $component->set("data.{$field}", self::formValue($field));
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

    private function assertMatchesSnapshot(string $name, Tenant $tenant): void
    {
        $response = $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->assertOk();

        $json = json_encode($response->json(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        $file = dirname(__DIR__)."/Fixtures/app-config-snapshot/{$name}.json";

        if (getenv('UPDATE_SNAPSHOTS')) {
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, $json);
        }

        $this->assertFileExists($file);
        $this->assertSame(file_get_contents($file), $json, "/v1/app-config ({$name}) differs from the snapshot.");
    }
}
