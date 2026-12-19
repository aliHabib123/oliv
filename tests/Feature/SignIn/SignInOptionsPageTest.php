<?php

namespace Tests\Feature\SignIn;

use App\Filament\Pages\Settings\SignInOptions;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreSignIn;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use App\Services\SignIn\OwnSignIn;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\FakesFirebase;
use Tests\TestCase;

/**
 * Card 8.12: the Sign-in options page. Owners and admins see either their store's own sign-in
 * (read-only, with the client id the app needs) or our Google and Apple form. The Apple private key
 * is stored encrypted and never sent back to the page; Google can't be on without Apple.
 */
class SignInOptionsPageTest extends TestCase
{
    use FakesFirebase;
    use MakesPortalUsers;
    use RefreshDatabase;

    private const GOOGLE = [
        'google_enabled' => true,
        'google_ios_client_id' => '123456789012-ios1.apps.googleusercontent.com',
        'google_android_client_id' => '123456789012-android1.apps.googleusercontent.com',
        'google_web_client_id' => '123456789012-web1.apps.googleusercontent.com',
    ];

    private FakeCommerceProvider $store;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->store = new FakeCommerceProvider;
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);
    }

    private static function appleKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);

        return $pem;
    }

    private function apple(string $key): array
    {
        return [
            'apple_enabled' => true,
            'apple_services_id' => 'com.acme.app.signin',
            'apple_team_id' => 'A1B2C3D4E5',
            'apple_key_id' => 'F6G7H8J9K0',
            'android_package' => 'com.acme.app',
            'apple_private_key' => $key,
        ];
    }

    public function test_owners_and_admins_open_the_page_and_editors_dont(): void
    {
        $owner = $this->makeClient($this->tenant);
        $page = $this->actingAs($owner)->get('/admin/sign-in-options')->assertOk()->assertSee('Sign-in options');
        $this->assertContains('Sign-in options', $this->sidebar($page));

        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        $this->flushSession();
        $this->actingAs($admin)->get('/admin/sign-in-options')->assertOk();

        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->flushSession();
        $this->actingAs($editor)->get('/admin/sign-in-options')->assertForbidden();
        $this->assertFalse(SignInOptions::shouldRegisterNavigation());
    }

    public function test_staff_are_sent_to_the_clients_list(): void
    {
        $this->actingAs($this->makeStaff())->get('/admin/sign-in-options')->assertRedirect('/admin/clients');
    }

    public function test_opening_the_page_checks_a_store_not_checked_yet(): void
    {
        $this->store->signIn = new StoreSignIn(true, null, 'shop.548380009.yottocode');

        $this->actingAs($this->makeClient($this->tenant))->get('/admin/sign-in-options')
            ->assertOk()
            ->assertSee('data-sign-in-path="store"', false)
            ->assertSee('Customer Account API client ID')
            ->assertSee('shop.548380009.yottocode://callback')
            ->assertDontSee('Offer Google sign-in');

        $this->assertSame(SignInSettings::PATH_STORE, SignInSettings::for($this->tenant)->path());
    }

    public function test_a_store_with_its_own_sign_in_saves_only_the_client_id(): void
    {
        $this->store->signIn = new StoreSignIn(true, null, 'shop.548380009.yottocode');
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(SignInOptions::class)
            ->fillForm(['store_client_id' => 'bad id!'])
            ->call('save')
            ->assertHasFormErrors(['store_client_id']);

        Livewire::test(SignInOptions::class)
            ->fillForm(['store_client_id' => 'shp_6f1c2a7e-1234-4cde-9abc-0123456789ab', ...self::GOOGLE])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = SignInSettings::for($this->tenant);
        $this->assertSame('shp_6f1c2a7e-1234-4cde-9abc-0123456789ab', $settings->store_client_id);
        $this->assertFalse($settings->google_enabled);
        $this->assertNotNull($settings->saved_at);
    }

    public function test_a_store_with_its_own_sign_in_is_guided_to_switch_google_and_apple_on_in_shopify(): void
    {
        $this->store->signIn = new StoreSignIn(true, null, 'shop.548380009.yottocode');

        $this->actingAs($this->makeClient($this->tenant))->get('/admin/sign-in-options')
            ->assertOk()
            ->assertSee('Offer Google and Apple sign-in')
            ->assertSee('data-sign-in-guide="store-social"', false)
            ->assertSeeInOrder(['Settings', 'Customer accounts', 'Authentication'])
            ->assertDontSee('Offer Google sign-in')
            ->assertDontSee('Offer Sign in with Apple');
    }

    public function test_saving_the_client_id_finishes_the_setup_step(): void
    {
        $this->store->signIn = new StoreSignIn(true, null, 'shop.548380009.yottocode');
        $this->actingAs($this->makeClient($this->tenant));
        $step = function (): SetupStatus {
            SetupChecklist::forget($this->tenant->id);

            return collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('key', 'sign_in')['status'];
        };

        Livewire::test(SignInOptions::class);
        $this->assertSame(SetupStatus::ToDo, $step());

        Livewire::test(SignInOptions::class)->fillForm(['store_client_id' => 'shp_6f1c2a7e'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(SetupStatus::Done, $step());
    }

    public function test_a_store_without_its_own_sign_in_shows_our_google_and_apple_form(): void
    {
        $this->actingAs($this->makeClient($this->tenant))->get('/admin/sign-in-options')
            ->assertOk()
            ->assertSee('data-sign-in-path="ours"', false)
            ->assertSee('Offer Google sign-in')
            ->assertSee('Offer Sign in with Apple')
            ->assertSee('How to get your Google client IDs')
            ->assertSee('How to set up Sign in with Apple')
            ->assertDontSee('Customer Account API client ID');
    }

    public function test_google_needs_apple(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(SignInOptions::class)
            ->fillForm(self::GOOGLE)
            ->call('save')
            ->assertHasFormErrors(['apple_enabled']);

        $this->assertFalse(SignInSettings::for($this->tenant)->exists && SignInSettings::for($this->tenant)->google_enabled);

        Livewire::test(SignInOptions::class)
            ->fillForm([...self::GOOGLE, ...$this->apple(self::appleKey())])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = SignInSettings::for($this->tenant);
        $this->assertTrue($settings->google_enabled);
        $this->assertTrue($settings->apple_enabled);
        $this->assertSame('123456789012-web1.apps.googleusercontent.com', $settings->google_web_client_id);
        $this->assertSame([], OwnSignIn::missing($settings));

        // Apple alone is fine.
        Livewire::test(SignInOptions::class)
            ->fillForm(['google_enabled' => false])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertFalse(SignInSettings::for($this->tenant)->google_enabled);
    }

    public function test_ids_are_checked(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(SignInOptions::class)
            ->fillForm([
                ...self::GOOGLE,
                'google_ios_client_id' => 'not-a-client-id',
                'google_web_client_id' => '',
                ...$this->apple('-----BEGIN PRIVATE KEY-----\nnope\n-----END PRIVATE KEY-----'),
                'apple_team_id' => 'abc',
            ])
            ->call('save')
            ->assertHasFormErrors(['google_ios_client_id', 'google_web_client_id', 'apple_team_id', 'apple_private_key']);

        // An RSA key isn't a Sign in with Apple key.
        $rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($rsa, $rsaPem);
        $this->assertNotNull(OwnSignIn::applePrivateKeyProblem($rsaPem));
        $this->assertNull(OwnSignIn::applePrivateKeyProblem(self::appleKey()));
    }

    public function test_the_android_package_is_needed_with_apple_and_suggested_from_firebase(): void
    {
        $this->tenant->forceFill(['firebase_android_config' => self::googleServicesJson(package: 'com.acme.fromfirebase')])->save();
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(SignInOptions::class)->assertSet('data.android_package', 'com.acme.fromfirebase');

        Livewire::test(SignInOptions::class)
            ->fillForm(['android_package' => ''] + $this->apple(self::appleKey()))
            ->call('save')
            ->assertHasFormErrors(['android_package' => 'required']);
        Livewire::test(SignInOptions::class)
            ->fillForm(['android_package' => 'not a package'] + $this->apple(self::appleKey()))
            ->call('save')
            ->assertHasFormErrors(['android_package']);
        Livewire::test(SignInOptions::class)
            ->fillForm(['android_package' => 'com.acme.shop'] + $this->apple(self::appleKey()))
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('com.acme.shop', SignInSettings::for($this->tenant)->android_package);
        Livewire::test(SignInOptions::class)->assertSet('data.android_package', 'com.acme.shop');
    }

    public function test_a_services_id_belongs_to_one_app(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'commerce_platform' => 'fake']);
        SignInSettings::for($other)->forceFill(['store_hosted_sign_in' => false, 'apple_services_id' => 'com.acme.app.signin'])->save();
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(SignInOptions::class)
            ->fillForm($this->apple(self::appleKey()))
            ->call('save')
            ->assertHasFormErrors(['apple_services_id']);

        Livewire::test(SignInOptions::class)
            ->fillForm(['apple_services_id' => 'com.acme.ios.signin'] + $this->apple(self::appleKey()))
            ->call('save')
            ->assertHasNoFormErrors();

        // The database refuses a second one too.
        $this->expectException(UniqueConstraintViolationException::class);
        SignInSettings::for($this->tenant)->forceFill(['apple_services_id' => 'com.acme.app.signin'])->save();
    }

    public function test_the_apple_key_is_encrypted_and_never_sent_back(): void
    {
        $key = self::appleKey();
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(SignInOptions::class)
            ->fillForm($this->apple($key))
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.apple_private_key', null);

        $stored = DB::table('sign_in_settings')->where('tenant_id', $this->tenant->id)->value('apple_private_key');
        $body = trim(str_replace(['-----BEGIN PRIVATE KEY-----', '-----END PRIVATE KEY-----'], '', $key));
        $this->assertStringNotContainsString(substr($body, 0, 40), $stored);
        $this->assertSame(OwnSignIn::normalizeKey($key), Crypt::decryptString($stored));
        $this->assertArrayNotHasKey('apple_private_key', SignInSettings::for($this->tenant)->toArray());

        // The page shows that a key is saved, never the key.
        $response = $this->get('/admin/sign-in-options')->assertOk()->assertSee('A key is saved');
        $this->assertStringNotContainsString(substr($body, 0, 40), $response->getContent());
        Livewire::test(SignInOptions::class)->assertSet('data.apple_private_key', null);

        // Saving with the field empty keeps the key; a new one replaces it.
        Livewire::test(SignInOptions::class)
            ->fillForm(['apple_team_id' => 'Z9Y8X7W6V5'])
            ->call('save')
            ->assertHasNoFormErrors();
        $settings = SignInSettings::for($this->tenant);
        $this->assertSame('Z9Y8X7W6V5', $settings->apple_team_id);
        $this->assertSame(OwnSignIn::normalizeKey($key), $settings->apple_private_key);

        $new = self::appleKey();
        Livewire::test(SignInOptions::class)->fillForm(['apple_private_key' => $new])->call('save')->assertHasNoFormErrors();
        $this->assertSame(OwnSignIn::normalizeKey($new), SignInSettings::for($this->tenant)->apple_private_key);
    }

    public function test_nothing_is_saved_before_the_store_is_checked(): void
    {
        $this->store->signIn = null;
        $this->actingAs($this->makeClient($this->tenant));

        $this->get('/admin/sign-in-options')->assertOk()->assertSee('We couldn\'t check your store yet', false);

        Livewire::test(SignInOptions::class)->call('save')->assertNotified('Not saved');
        $this->assertFalse(SignInSettings::for($this->tenant)->exists);

        $this->store->signIn = new StoreSignIn(false);
        Livewire::test(SignInOptions::class)->call('checkStore')->assertNotified('Store checked');
        $this->assertSame(SignInSettings::PATH_OURS, SignInSettings::for($this->tenant)->path());
    }

    public function test_a_client_only_sees_their_own_settings(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'commerce_platform' => 'fake']);
        SignInSettings::for($other)->forceFill(['store_hosted_sign_in' => false, 'apple_team_id' => 'OTHER12345'])->save();
        SignInSettings::for($this->tenant)->forceFill(['store_hosted_sign_in' => false, 'apple_team_id' => 'MINE123456', 'apple_enabled' => true])->save();

        $this->actingAs($this->makeClient($this->tenant))->get('/admin/sign-in-options')
            ->assertOk()
            ->assertSee('MINE123456')
            ->assertDontSee('OTHER12345');
    }
}
