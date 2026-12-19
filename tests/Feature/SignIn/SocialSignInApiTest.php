<?php

namespace Tests\Feature\SignIn;

use App\Models\CustomerToken;
use App\Models\SignInSettings;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Customer\CustomerApiTestCase;
use Tests\Support\FakesFirebase;

/**
 * Card 8.12 path 2: on a classic store the app offers our own Google and Apple buttons; the server
 * checks the ID token against the provider's keys (faked here) and signs the shopper in as the
 * store customer with that verified email, creating one when there is none.
 */
class SocialSignInApiTest extends CustomerApiTestCase
{
    use FakesFirebase;

    private const GOOGLE_WEB = '123456789012-web1abc.apps.googleusercontent.com';

    private const BUNDLE = 'com.acme.app';

    private const SERVICES_ID = 'com.acme.app.signin';

    /** @var array<string, array{0: string, 1: array}> provider => [private key PEM, JWKS] */
    private array $keys = [];

    private int $keyFetches = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['google', 'apple'] as $provider) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            openssl_pkey_export($key, $pem);
            $rsa = openssl_pkey_get_details($key)['rsa'];
            $b64 = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
            $this->keys[$provider] = [$pem, ['keys' => [['kty' => 'RSA', 'kid' => "{$provider}-1", 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])]]]];
        }

        Http::fake(function (Request $request) {
            $this->keyFetches++;

            return match (true) {
                str_contains($request->url(), 'googleapis.com/oauth2/v3/certs') => Http::response($this->keys['google'][1]),
                str_contains($request->url(), 'appleid.apple.com/auth/keys') => Http::response($this->keys['apple'][1]),
                default => throw new \RuntimeException('Unexpected request '.$request->url()),
            };
        });

        $this->tenant->forceFill(['firebase_ios_config' => self::googleServiceInfoPlist(bundleId: self::BUNDLE), 'firebase_android_config' => self::googleServicesJson(package: 'com.acme.app')])->save();
        SignInSettings::for($this->tenant)->forceFill([
            'store_hosted_sign_in' => false,
            'store_checked_at' => now(),
            'google_enabled' => true,
            'google_ios_client_id' => '123456789012-ios1abc.apps.googleusercontent.com',
            'google_android_client_id' => '123456789012-and1abc.apps.googleusercontent.com',
            'google_web_client_id' => self::GOOGLE_WEB,
            'apple_enabled' => true,
            'apple_services_id' => self::SERVICES_ID,
            'apple_team_id' => 'A1B2C3D4E5',
            'apple_key_id' => 'F6G7H8J9K0',
            'android_package' => 'com.acme.shop',
            'apple_private_key' => "-----BEGIN PRIVATE KEY-----\nkey\n-----END PRIVATE KEY-----\n",
            'saved_at' => now(),
        ])->save();
    }

    private function googleToken(array $claims = [], string $kid = 'google-1'): string
    {
        return JWT::encode($claims + [
            'iss' => 'https://accounts.google.com',
            'aud' => self::GOOGLE_WEB,
            'sub' => '1100220033',
            'email' => 'Sara.Ali@Example.com',
            'email_verified' => true,
            'given_name' => 'Sara',
            'family_name' => 'Ali',
            'nonce' => 'google-nonce-1',
            'iat' => time(),
            'exp' => time() + 3600,
        ], $this->keys['google'][0], 'RS256', $kid);
    }

    private function appleToken(array $claims = []): string
    {
        return JWT::encode($claims + [
            'iss' => 'https://appleid.apple.com',
            'aud' => self::BUNDLE,
            'sub' => '001234.abcd.1234',
            'email' => 'x7k2m9p4q1@privaterelay.appleid.com',
            'email_verified' => 'true',
            'is_private_email' => 'true',
            'nonce' => hash('sha256', 'raw-nonce-1'),
            'iat' => time(),
            'exp' => time() + 600,
        ], $this->keys['apple'][0], 'RS256', 'apple-1');
    }

    private function google(string $token, string $nonce = 'google-nonce-1'): TestResponse
    {
        return $this->customerApi('POST', 'social-login', ['provider' => 'google', 'id_token' => $token, 'nonce' => $nonce]);
    }

    public function test_sign_in_options_offer_google_and_apple_on_a_classic_store(): void
    {
        $this->assertContract($this->customerApi('GET', 'sign-in-options'), 'sign_in_options')
            ->assertJsonPath('method', 'password')
            ->assertJsonPath('social.google.web_client_id', self::GOOGLE_WEB)
            ->assertJsonPath('social.apple.services_id', self::SERVICES_ID)
            ->assertJsonPath('social.apple.redirect_uri', url('/api/v1/customer/social-login/apple/callback'));

        // Google without Apple is never offered.
        SignInSettings::for($this->tenant)->forceFill(['apple_enabled' => false])->save();
        $this->customerApi('GET', 'sign-in-options')->assertJsonPath('social', ['google' => null, 'apple' => null]);
        $this->assertError($this->google($this->googleToken()), 409, 'sign_in_not_offered');
    }

    public function test_google_signs_in_an_existing_customer_without_a_password_by_verified_email(): void
    {
        // E.g. created by an order: no one holds a password for it.
        $existing = $this->store->seedCustomer('sara.ali@example.com', '', ['first_name' => 'Sara', 'last_name' => 'Ali']);

        $response = $this->assertContract($this->google($this->googleToken())->assertOk(), 'session');

        $response->assertJsonPath('sign_in', 'google')->assertJsonPath('customer.id', $existing)->assertJsonPath('created', false);
        $this->assertCount(1, $this->store->accounts);
        $this->assertSame(CustomerToken::SIGN_IN_GOOGLE, CustomerToken::sole()->sign_in);

        // The session works with the customer routes and renews as google.
        $token = $response->json('token');
        $this->customerApi('GET', 'profile', token: $token)->assertOk()->assertJsonPath('customer.email', 'sara.ali@example.com');
        $this->customerApi('POST', 'token/renew', token: $token)->assertOk()->assertJsonPath('sign_in', 'google');
    }

    public function test_apple_creates_a_customer_with_the_private_relay_email_and_the_first_time_name(): void
    {
        $response = $this->assertContract($this->customerApi('POST', 'social-login', [
            'provider' => 'apple', 'id_token' => $this->appleToken(), 'nonce' => 'raw-nonce-1', 'first_name' => 'Sara', 'last_name' => 'Ali',
        ])->assertOk(), 'session');

        $response->assertJsonPath('sign_in', 'apple')
            ->assertJsonPath('created', true)
            ->assertJsonPath('customer.email', 'x7k2m9p4q1@privaterelay.appleid.com')
            ->assertJsonPath('customer.first_name', 'Sara');

        // Later sign-ins come without a name and find the same customer.
        $this->customerApi('POST', 'social-login', ['provider' => 'apple', 'id_token' => $this->appleToken(), 'nonce' => 'raw-nonce-1'])
            ->assertOk()
            ->assertJsonPath('customer.id', $response->json('customer.id'))
            ->assertJsonPath('customer.first_name', 'Sara')
            ->assertJsonPath('created', false);
        $this->assertCount(1, $this->store->accounts);
    }

    public function test_apple_on_android_signs_in_with_the_services_id(): void
    {
        $this->customerApi('POST', 'social-login', ['provider' => 'apple', 'id_token' => $this->appleToken(['aud' => self::SERVICES_ID]), 'nonce' => 'raw-nonce-1'])->assertOk();
    }

    public function test_a_password_account_is_never_handed_over(): void
    {
        // Someone signed up with the shopper's email and a password (verified or not: never trusted).
        $attacker = $this->store->seedCustomer('sara.ali@example.com', 'attacker-password', ['email_verified' => true]);

        $this->assertError($this->google($this->googleToken()), 409, 'account_exists_sign_in_with_password');
        $this->assertSame(0, CustomerToken::count());
        $this->assertSame([], array_filter($this->store->sessions, fn (string $id) => $id === $attacker));

        // An account nobody holds a password for (e.g. created by an order) is linked.
        $this->store->accounts[$attacker]['password'] = '';
        $this->google($this->googleToken())->assertOk()->assertJsonPath('customer.id', $attacker);
    }

    public function test_an_unverified_email_is_refused(): void
    {
        $this->assertError($this->google($this->googleToken(['email_verified' => false])), 403, 'email_unverified');
        $this->assertError($this->google($this->googleToken(['email' => null])), 403, 'email_unverified');
        $this->assertSame([], $this->store->accounts);
        $this->assertSame(0, CustomerToken::count());
    }

    public function test_a_token_not_for_this_app_or_not_genuine_is_refused(): void
    {
        $refused = [
            'wrong audience' => $this->googleToken(['aud' => '999-other.apps.googleusercontent.com']),
            'wrong issuer' => $this->googleToken(['iss' => 'https://evil.example']),
            'expired' => $this->googleToken(['exp' => time() - 3600, 'iat' => time() - 7200]),
            'unknown key' => $this->googleToken([], 'google-unknown'),
            'another nonce' => $this->googleToken(['nonce' => 'abc']),
            'no nonce in the token' => $this->googleToken(['nonce' => null]),
            'signed by apple' => $this->appleToken(['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_WEB]),
            'garbage' => 'not-a-jwt',
        ];

        foreach (array_keys($refused) as $i => $case) {
            // One address per case: the login limit is 5 a minute per address.
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.{$i}"]);
            $this->assertSame(401, $this->google($refused[$case])->status(), $case);
        }

        // Another client's app is another audience.
        $other = SignInSettings::for($this->otherTenant)->forceFill(['store_hosted_sign_in' => false, 'google_enabled' => true, 'apple_enabled' => true, 'google_ios_client_id' => '5-a.apps.googleusercontent.com', 'google_android_client_id' => '5-b.apps.googleusercontent.com', 'google_web_client_id' => '5-c.apps.googleusercontent.com', 'apple_services_id' => 'com.other.signin', 'apple_team_id' => 'A1B2C3D4E5', 'apple_key_id' => 'F6G7H8J9K0', 'android_package' => 'com.other.app', 'saved_at' => now()]);
        $other->apple_private_key = 'key';
        $other->save();
        $this->assertError($this->customerApi('POST', 'social-login', ['provider' => 'google', 'id_token' => $this->googleToken(), 'nonce' => 'google-nonce-1'], tenant: $this->otherTenant), 401, 'invalid_credentials');

        // A nonce is always required.
        $this->assertError($this->customerApi('POST', 'social-login', ['provider' => 'google', 'id_token' => $this->googleToken()]), 422, 'validation_failed');

        $this->assertSame(0, CustomerToken::count());
    }

    public function test_the_apple_nonce_must_match(): void
    {
        $apple = fn (array $body) => $this->customerApi('POST', 'social-login', ['provider' => 'apple', 'id_token' => $this->appleToken()] + $body);

        $this->assertError($apple(['nonce' => 'another-nonce']), 401, 'invalid_credentials');
        $this->assertError($apple([]), 422, 'validation_failed');
        $apple(['nonce' => 'raw-nonce-1'])->assertOk();
    }

    public function test_provider_keys_are_cached_and_refetched_when_rotated(): void
    {
        $this->google($this->googleToken())->assertOk();
        $this->google($this->googleToken())->assertOk();
        $this->assertSame(1, $this->keyFetches);

        $this->google($this->googleToken([], 'google-rotated'))->assertUnauthorized();
        $this->assertSame(2, $this->keyFetches);

        // Unknown key ids don't fetch again within a minute.
        $this->google($this->googleToken([], 'google-rotated-2'))->assertUnauthorized();
        $this->assertSame(2, $this->keyFetches);

        // The keys are the same for every client: one fetch serves them all.
        $this->travel(61)->seconds();
        $this->google($this->googleToken([], 'google-rotated-3'))->assertUnauthorized();
        $this->assertSame(3, $this->keyFetches);
        $this->assertTrue(cache()->has('sign-in:jwks:google'));
    }

    public function test_a_store_with_its_own_sign_in_never_takes_our_buttons(): void
    {
        SignInSettings::for($this->tenant)->forceFill(['store_hosted_sign_in' => true, 'store_client_id' => 'shp_client_1', 'store_callback_scheme' => 'shop.1.yottocode'])->save();

        $this->assertError($this->google($this->googleToken()), 409, 'sign_in_not_offered');
    }

    public function test_apple_on_android_returns_to_the_clients_app(): void
    {
        $token = $this->appleToken(['aud' => self::SERVICES_ID]);
        $state = self::SERVICES_ID.':r4nd0m';

        // The package is the client's setting, not the one in its Firebase file (com.acme.app).
        $this->post('/api/v1/customer/social-login/apple/callback', ['code' => 'c1', 'id_token' => $token, 'state' => $state, 'user' => '{"name":{"firstName":"Sara"}}'])
            ->assertStatus(307)
            ->assertRedirect('intent://callback?'.http_build_query(['code' => 'c1', 'id_token' => $token, 'state' => $state, 'user' => '{"name":{"firstName":"Sara"}}']).'#Intent;package=com.acme.shop;scheme=signinwithapple;end');

        // A client without Android Firebase files works the same.
        $this->tenant->forceFill(['firebase_android_config' => null])->save();
        $this->post('/api/v1/customer/social-login/apple/callback', ['code' => 'c1', 'id_token' => $token, 'state' => $state])->assertStatus(307);
    }

    public function test_a_cancelled_apple_sign_in_on_android_still_returns_to_the_app(): void
    {
        // Apple posts only the error and the app's state ("<services id>:<random>").
        $this->post('/api/v1/customer/social-login/apple/callback', ['error' => 'user_cancelled_authorize', 'state' => self::SERVICES_ID.':r4nd0m'])
            ->assertStatus(307)
            ->assertRedirect('intent://callback?'.http_build_query(['state' => self::SERVICES_ID.':r4nd0m', 'error' => 'user_cancelled_authorize']).'#Intent;package=com.acme.shop;scheme=signinwithapple;end');
    }

    public function test_an_apple_return_for_no_known_app_is_a_short_page_not_json(): void
    {
        foreach ([
            ['id_token' => $this->appleToken(['aud' => 'com.unknown'])],
            ['error' => 'user_cancelled_authorize', 'state' => 'com.unknown:r4nd0m'],
            ['error' => 'user_cancelled_authorize'],
        ] as $body) {
            $response = $this->post('/api/v1/customer/social-login/apple/callback', $body)->assertNotFound();
            $this->assertStringContainsString('text/html', $response->headers->get('Content-Type'));
            $response->assertSee('Go back to the app');
        }

        // Without its package (e.g. saved before the setting existed), the app can't be reached either.
        SignInSettings::for($this->tenant)->forceFill(['android_package' => null])->save();
        $this->post('/api/v1/customer/social-login/apple/callback', ['error' => 'user_cancelled_authorize', 'state' => self::SERVICES_ID.':x'])->assertNotFound();
    }

    public function test_a_google_session_cant_change_its_email_or_password_and_deletes_without_one(): void
    {
        $token = $this->google($this->googleToken())->json('token');

        $this->assertError($this->customerApi('POST', 'profile/update', ['email' => 'new@example.com'], $token), 422, 'validation_failed');
        $this->customerApi('POST', 'delete', [], $token)->assertOk();
    }
}
