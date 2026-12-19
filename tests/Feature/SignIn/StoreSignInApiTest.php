<?php

namespace Tests\Feature\SignIn;

use App\Models\Cart;
use App\Models\CustomerToken;
use App\Models\SignInSettings;
use App\Services\Commerce\Data\HostedSignIn;
use App\Services\Customer\CustomerSessions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Customer\CustomerApiTestCase;

/**
 * Card 8.12 path 1: on a store with its own sign-in page (Shopify's new customer accounts) the app
 * signs shoppers in there; our API swaps the code for the store's session and the usual customer,
 * cart and checkout routes work with it. Email and password are refused on those stores.
 */
class StoreSignInApiTest extends CustomerApiTestCase
{
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

    private const REDIRECT = 'shop.548380009.yottocode://callback';

    private string $customerId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store->hosted = new HostedSignIn('https://shopify.com/authentication/548380009/oauth/authorize', 'openid email customer-account-api:full');
        $this->customerId = $this->store->seedCustomer('sara.ali@example.com', 'unused', ['first_name' => 'Sara', 'last_name' => 'Ali']);
        $this->storeSignIn();
    }

    private function storeSignIn(?string $clientId = 'shp_client_1'): void
    {
        SignInSettings::for($this->tenant)->forceFill([
            'store_hosted_sign_in' => true,
            'store_callback_scheme' => 'shop.548380009.yottocode',
            'store_checked_at' => now(),
            'store_client_id' => $clientId,
            'saved_at' => now(),
        ])->save();
    }

    private function code(string $code = 'code-1', ?string $nonce = 'nonce-1'): array
    {
        $this->store->hostedCodes[$code] = ['customer_id' => $this->customerId, 'client_id' => 'shp_client_1', 'verifier' => self::VERIFIER, 'redirect_uri' => self::REDIRECT, 'nonce' => $nonce];

        return array_filter(['code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::REDIRECT, 'nonce' => $nonce]);
    }

    public function test_sign_in_options_give_the_app_the_store_sign_in_page(): void
    {
        $response = $this->assertContract($this->customerApi('GET', 'sign-in-options')->assertOk(), 'sign_in_options');

        $response->assertJsonPath('method', 'store')
            ->assertJsonPath('store.authorization_endpoint', 'https://shopify.com/authentication/548380009/oauth/authorize')
            ->assertJsonPath('store.client_id', 'shp_client_1')
            ->assertJsonPath('store.redirect_uri', self::REDIRECT)
            ->assertJsonPath('store.scope', 'openid email customer-account-api:full')
            ->assertJsonPath('social', ['google' => null, 'apple' => null]);
    }

    public function test_without_the_client_id_or_the_store_page_sign_in_is_not_offered(): void
    {
        $this->storeSignIn(null);
        $this->assertContract($this->customerApi('GET', 'sign-in-options'), 'sign_in_options')->assertJsonPath('method', 'none');

        $this->storeSignIn();
        $this->store->hosted = null;
        $this->assertContract($this->customerApi('GET', 'sign-in-options'), 'sign_in_options')->assertJsonPath('method', 'none');
    }

    public function test_a_classic_store_signs_in_with_email_and_password(): void
    {
        SignInSettings::for($this->tenant)->forceFill(['store_hosted_sign_in' => false])->save();

        $this->assertContract($this->customerApi('GET', 'sign-in-options'), 'sign_in_options')
            ->assertJsonPath('method', 'password')
            ->assertJsonPath('store', null);
        $this->assertError($this->customerApi('POST', 'store-login', $this->code()), 409, 'sign_in_not_offered');

        // A client whose store wasn't checked yet keeps email and password.
        $this->assertContract($this->customerApi('GET', 'sign-in-options', tenant: $this->otherTenant), 'sign_in_options')->assertJsonPath('method', 'password');
    }

    public function test_the_code_signs_the_shopper_in_and_the_session_works_everywhere(): void
    {
        $response = $this->assertContract($this->customerApi('POST', 'store-login', $this->code())->assertOk(), 'session');
        $response->assertJsonPath('sign_in', 'store')->assertJsonPath('created', false)->assertJsonPath('customer.id', $this->customerId)->assertJsonPath('customer.first_name', 'Sara');
        $token = $response->json('token');

        $record = CustomerToken::where('customer_id', $this->customerId)->sole();
        $this->assertSame(CustomerToken::SIGN_IN_STORE, $record->sign_in);
        $this->assertArrayHasKey($record->platform_token, $this->store->hostedSessions);
        $this->assertStringNotContainsString($record->platform_token, $response->getContent());

        $this->customerApi('GET', 'profile', token: $token)->assertOk()->assertJsonPath('customer.email', 'sara.ali@example.com');
        $this->customerApi('POST', 'addresses/create', $this->address(), $token)->assertCreated();
        $this->customerApi('GET', 'orders', token: $token)->assertOk();

        // Renewing gives a new token of ours and keeps sign_in, without spending the store's refresh token.
        $renewed = $this->assertContract($this->customerApi('POST', 'token/renew', token: $token)->assertOk(), 'session');
        $renewed->assertJsonPath('sign_in', 'store')->assertJsonPath('created', false);
        $this->customerApi('GET', 'profile', token: $token)->assertUnauthorized();
        $newRecord = CustomerToken::where('customer_id', $this->customerId)->whereNull('revoked_at')->sole();
        $this->assertArrayHasKey($newRecord->platform_token, $this->store->hostedSessions);
        $this->assertSame(0, $this->store->refreshCalls);

        // Signing out ends the store's session too.
        $this->customerApi('POST', 'logout', token: $renewed->json('token'))->assertOk();
        $this->assertArrayNotHasKey($newRecord->platform_token, $this->store->sessions);
        $this->customerApi('GET', 'profile', token: $renewed->json('token'))->assertUnauthorized();
    }

    public function test_the_session_outlives_the_stores_access_token(): void
    {
        $response = $this->customerApi('POST', 'store-login', $this->code())->assertOk();
        $token = $response->json('token');
        $this->assertTrue(now()->addDays(29)->isBefore($response->json('expires_at')));
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-1', 'X-Customer-Token' => $token];
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers)->assertOk();
        $before = CustomerToken::sole()->platform_token;
        $cartId = array_key_first($this->store->carts);

        // Idle past the store's hour-long access token: the next call still works, on a refreshed one.
        $this->travel(2)->hours();
        $this->customerApi('GET', 'profile', token: $token)->assertOk()->assertJsonPath('customer.id', $this->customerId);
        $after = CustomerToken::sole()->platform_token;
        $this->assertNotSame($before, $after);
        $this->assertArrayHasKey($after, $this->store->hostedSessions);
        $this->assertArrayNotHasKey($before, $this->store->sessions);

        // The refresh happened on a non-cart request: the next cart call still puts the new token on the cart.
        $this->assertSame($before, $this->store->cartBuyers[$cartId]);
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers)->assertOk();
        $this->assertSame($after, $this->store->cartBuyers[$cartId]);
        $this->assertSame(hash('sha256', $after), Cart::sole()->buyer_session_hash);

        // Once is enough while the session doesn't change.
        $this->store->cartBuyers[$cartId] = 'marker';
        $this->getJson('/api/v1/cart', $headers)->assertOk();
        $this->assertSame('marker', $this->store->cartBuyers[$cartId]);
    }

    public function test_the_refresh_lock_is_only_taken_when_due_and_a_busy_lock_keeps_the_session(): void
    {
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $record = CustomerToken::sole();
        $lock = Cache::lock("customer-token:{$this->tenant->id}:{$record->id}:refresh", 60);
        $this->assertTrue($lock->get());
        CustomerSessions::$refreshWaitSeconds = 0;

        try {
            // Not due: no refresh attempt, so a held lock doesn't matter.
            $this->customerApi('GET', 'profile', token: $token)->assertOk();
            $this->assertSame(0, $this->store->refreshCalls);

            // Due while another request holds the lock: the session is kept unchanged, no 500.
            $this->travel(2)->hours();
            $lock->forceRelease();
            $this->assertTrue($lock->get());
            $this->customerApi('GET', 'profile', token: $token)->assertOk();
            $this->assertSame($record->platform_token, CustomerToken::sole()->platform_token);
            $this->assertNull(CustomerToken::sole()->revoked_at);
            $this->assertSame(0, $this->store->refreshCalls);

            // Once the lock is free, the next call refreshes.
            $lock->release();
            $this->customerApi('GET', 'profile', token: $token)->assertOk();
            $this->assertSame(1, $this->store->refreshCalls);
            $this->assertNotSame($record->platform_token, CustomerToken::sole()->platform_token);
        } finally {
            CustomerSessions::$refreshWaitSeconds = 10;
            $lock->forceRelease();
        }
    }

    public function test_a_refresh_racing_a_logout_never_writes_credentials_back(): void
    {
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $record = CustomerToken::sole();
        // Another request signs the shopper out while this one refreshes.
        $this->store->onRefresh = fn () => app(CustomerSessions::class)->revoke(CustomerToken::find($record->id));

        $this->travel(2)->hours();
        $this->assertError($this->customerApi('GET', 'profile', token: $token), 401, 'token_invalid');

        $this->assertNotNull(CustomerToken::sole()->revoked_at);
        $this->assertNull(DB::table('customer_tokens')->where('id', $record->id)->value('platform_token'));
    }

    public function test_renew_uses_the_stored_credentials_not_the_ones_read_earlier_in_the_request(): void
    {
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $record = CustomerToken::sole();
        $record->forceFill(['last_used_at' => now()->subHour()])->saveQuietly();

        // While this request is under way, another one refreshes the store's credentials.
        $refreshed = $this->store->sessionFor($this->customerId);
        $this->store->hostedSessions[$refreshed] = now()->addHour()->toImmutable();
        $this->store->onCustomer = function () use ($record, $refreshed): void {
            $this->store->onCustomer = null;
            CustomerToken::whereKey($record->id)->update(['platform_token' => Crypt::encryptString($refreshed)]);
        };

        $this->customerApi('POST', 'token/renew', token: $token)->assertOk();

        $this->assertSame([$refreshed], $this->store->renewedTokens);
        $this->assertSame($refreshed, CustomerToken::whereNull('revoked_at')->sole()->platform_token);
    }

    public function test_a_store_session_the_store_ended_is_signed_out(): void
    {
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $this->store->sessions = [];

        $this->travel(2)->hours();
        $this->assertError($this->customerApi('GET', 'profile', token: $token), 401, 'token_invalid');
        $this->assertNotNull(CustomerToken::sole()->revoked_at);
    }

    public function test_revoked_and_replaced_sessions_keep_no_store_credentials(): void
    {
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $renewed = $this->customerApi('POST', 'token/renew', token: $token)->json('token');

        $replaced = CustomerToken::whereNotNull('revoked_at')->sole();
        $this->assertNull(DB::table('customer_tokens')->where('id', $replaced->id)->value('platform_token'));

        $this->customerApi('POST', 'logout', token: $renewed)->assertOk();
        $this->assertSame([null, null], DB::table('customer_tokens')->orderBy('id')->pluck('platform_token')->all());

        // Every session of a deleted account too.
        [$other] = $this->signIn(email: 'omar@example.com');
        app(CustomerSessions::class)->revokeAll($this->tenant, CustomerToken::whereNotNull('platform_token')->sole()->customer_id);
        $this->assertSame(0, CustomerToken::whereNotNull('platform_token')->count());
        $this->customerApi('GET', 'profile', token: $other)->assertUnauthorized();
    }

    public function test_a_first_sign_in_that_created_the_account_says_so(): void
    {
        $body = $this->code('code-new');
        $this->store->hostedCodes['code-new']['created'] = true;

        $this->assertContract($this->customerApi('POST', 'store-login', $body)->assertOk(), 'session')->assertJsonPath('created', true);
    }

    public function test_a_refused_code_is_invalid_credentials(): void
    {
        $this->assertError($this->customerApi('POST', 'store-login', ['code' => 'unknown'] + $this->code()), 401, 'invalid_credentials');
        $this->assertError($this->customerApi('POST', 'store-login', ['code_verifier' => str_repeat('x', 43)] + $this->code('code-2')), 401, 'invalid_credentials');
        $this->assertError($this->customerApi('POST', 'store-login', ['nonce' => 'another-nonce'] + $this->code('code-3')), 401, 'invalid_credentials');

        // A code works once.
        $body = $this->code('code-4');
        $this->customerApi('POST', 'store-login', $body)->assertOk();
        $this->assertError($this->customerApi('POST', 'store-login', $body), 401, 'invalid_credentials');

        $this->assertSame(1, CustomerToken::count());
    }

    public function test_the_body_is_checked(): void
    {
        $this->assertError($this->customerApi('POST', 'store-login', array_diff_key($this->code(), ['nonce' => 1])), 422, 'validation_failed');
        $this->assertError($this->customerApi('POST', 'store-login', ['redirect_uri' => 'https://evil.example/callback'] + $this->code()), 422, 'validation_failed');
        $this->assertError($this->customerApi('POST', 'store-login', ['code_verifier' => 'short'] + $this->code()), 422, 'validation_failed');
        $this->assertError($this->customerApi('POST', 'store-login', ['code' => 'code-1']), 422, 'validation_failed');
    }

    public function test_email_and_password_are_refused_on_a_store_with_its_own_sign_in(): void
    {
        $this->assertError($this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'unused']), 409, 'sign_in_not_offered');
        $this->assertError($this->customerApi('POST', 'signup', ['email' => 'new@example.com', 'password' => 'long-enough']), 409, 'sign_in_not_offered');
        $this->assertError($this->customerApi('POST', 'password/reset', ['email' => 'sara.ali@example.com']), 409, 'sign_in_not_offered');
        $this->assertSame([], $this->store->passwordResets);
    }

    public function test_a_store_session_changes_its_name_but_not_its_email_or_password_and_deletes_without_one(): void
    {
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');

        $this->customerApi('POST', 'profile/update', ['first_name' => 'Sarah'], $token)->assertOk()->assertJsonPath('customer.first_name', 'Sarah');

        $response = $this->assertError($this->customerApi('POST', 'profile/update', ['email' => 'other@example.com'], $token), 422, 'validation_failed');
        $this->assertArrayHasKey('email', $response->json('errors'));
        $response = $this->assertError($this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => 'x'], $token), 422, 'validation_failed');
        $this->assertArrayHasKey('password', $response->json('errors'));

        $this->customerApi('POST', 'delete', [], $token)->assertOk();
        $this->assertSame([$this->customerId], $this->store->erasureRequests);
    }

    public function test_a_password_session_still_needs_its_password_to_delete(): void
    {
        SignInSettings::for($this->tenant)->forceFill(['store_hosted_sign_in' => false])->save();
        [$token] = $this->signIn(email: 'omar@example.com');

        $this->assertError($this->customerApi('POST', 'delete', [], $token), 422, 'validation_failed');
    }

    public function test_after_sign_out_a_guest_gets_none_of_the_shoppers_cart(): void
    {
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-1'];
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers + ['X-Customer-Token' => $token])->assertOk();
        $signedInCart = array_key_first($this->store->carts);
        $this->assertNotNull($this->store->cartBuyers[$signedInCart]);

        $this->customerApi('POST', 'logout', token: $token, headers: ['X-Device-ID' => 'device-1'])->assertOk();

        $this->getJson('/api/v1/cart', $headers)->assertOk()->assertJsonPath('data', null);
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers)->assertOk()->assertJsonPath('data.total_quantity', 1);
        $guestCart = array_key_last($this->store->carts);
        $this->assertNotSame($signedInCart, $guestCart);
        $this->assertNull($this->store->cartBuyers[$guestCart]);
    }

    public function test_deleting_the_account_leaves_no_cart_on_any_device(): void
    {
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');

        foreach (['device-1', 'device-2'] as $device) {
            $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => $device, 'X-Customer-Token' => $token])->assertOk();
        }

        $this->customerApi('POST', 'delete', [], $token)->assertOk();

        $this->assertSame(0, Cart::count());
        $this->getJson('/api/v1/cart', ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-2'])->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_guest_or_another_shopper_never_carries_on_a_signed_in_shoppers_cart(): void
    {
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-1'];
        $add = fn (array $extra = []) => $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers + $extra)->assertOk();
        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $add(['X-Customer-Token' => $token]);
        $first = array_key_last($this->store->carts);

        // The app forgot to call logout: the guest still gets a new cart, not the shopper's.
        $this->getJson('/api/v1/cart', $headers)->assertOk()->assertJsonPath('data', null);
        $add();
        $guest = array_key_last($this->store->carts);
        $this->assertNotSame($first, $guest);
        $this->assertNull($this->store->cartBuyers[$guest]);

        // Another shopper signs in on the device after the first one used a cart: a new cart too.
        $add(['X-Customer-Token' => $token]);
        $mine = array_key_last($this->store->carts);
        $this->assertSame($guest, $mine, 'a guest cart is adopted at sign-in');
        [$otherToken] = $this->signIn(email: 'omar@example.com');
        $add(['X-Customer-Token' => $otherToken]);
        $this->assertNotSame($mine, array_key_last($this->store->carts));
        $this->assertNotSame($this->store->cartBuyers[$mine], $this->store->cartBuyers[array_key_last($this->store->carts)]);
    }

    public function test_the_signed_in_shopper_is_put_on_a_cart_started_as_a_guest(): void
    {
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-1'];
        $add = fn (array $extra = []) => $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers + $extra)->assertOk();

        $add();
        $cartId = array_key_first($this->store->carts);
        $this->assertNull($this->store->cartBuyers[$cartId]);

        $token = $this->customerApi('POST', 'store-login', $this->code())->json('token');
        $platformToken = CustomerToken::whereNull('revoked_at')->sole()->platform_token;

        $add(['X-Customer-Token' => $token]);
        $this->assertSame($platformToken, $this->store->cartBuyers[$cartId]);
        $this->assertCount(1, $this->store->carts);

        // Once is enough: the cart now belongs to the shopper.
        $this->store->cartBuyers[$cartId] = 'marker';
        $add(['X-Customer-Token' => $token]);
        $this->assertSame('marker', $this->store->cartBuyers[$cartId]);
    }
}
