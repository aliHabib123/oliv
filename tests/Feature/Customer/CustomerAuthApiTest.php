<?php

namespace Tests\Feature\Customer;

use App\Models\CustomerToken;
use Illuminate\Support\Facades\DB;

class CustomerAuthApiTest extends CustomerApiTestCase
{
    public function test_signup_creates_the_account_and_signs_in(): void
    {
        $response = $this->assertContract($this->customerApi('POST', 'signup', [
            'email' => 'Sara.Ali@Example.com',
            'password' => 'secret-pass',
            'first_name' => 'Sara',
            'last_name' => 'Ali',
            'phone' => '+971501234567',
            'accepts_marketing' => true,
        ])->assertCreated(), 'session');

        $response->assertJsonPath('customer.email', 'sara.ali@example.com')
            ->assertJsonPath('created', true)
            ->assertJsonPath('customer.phone', '+971501234567')
            ->assertJsonPath('customer.accepts_marketing', true)
            ->assertJsonPath('customer.default_address', null);

        $this->customerApi('GET', 'profile', token: $response->json('token'))->assertOk()->assertJsonPath('customer.first_name', 'Sara');
    }

    public function test_signup_with_only_email_and_password(): void
    {
        $this->assertContract($this->customerApi('POST', 'signup', ['email' => 'new@example.com', 'password' => 'secret-pass'])->assertCreated(), 'session')
            ->assertJsonPath('customer.first_name', null)
            ->assertJsonPath('customer.accepts_marketing', false);
    }

    public function test_signup_with_an_email_in_use_is_a_field_error_in_the_shoppers_language(): void
    {
        $this->signIn();

        $this->assertError($this->customerApi('POST', 'signup', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass']), 422, 'validation_failed')
            ->assertJsonPath('errors.email.0', 'An account with this email already exists.');

        $this->assertError($this->customerApi('POST', 'signup', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass'], headers: ['Accept-Language' => 'ar-AE,ar;q=0.9']), 422, 'validation_failed')
            ->assertJsonPath('message', 'يرجى التحقق من الحقول المحددة.')
            ->assertJsonPath('errors.email.0', 'يوجد حساب بهذا البريد الإلكتروني بالفعل.');
    }

    public function test_signup_validates_the_request(): void
    {
        $response = $this->assertError($this->customerApi('POST', 'signup', ['email' => 'not-an-email', 'password' => 'short', 'phone' => '0501234567']), 422, 'validation_failed');

        $this->assertEqualsCanonicalizing(['email', 'password', 'phone'], array_keys($response->json('errors')));

        $this->assertError($this->customerApi('POST', 'signup', ['email' => 'a@example.com', 'password' => 'short'], headers: ['Accept-Language' => 'ar']), 422, 'validation_failed')
            ->assertJsonPath('errors.password.0', 'يجب أن يتكون كلمة المرور من 8 أحرف على الأقل.');
    }

    public function test_login(): void
    {
        $this->store->seedCustomer('sara.ali@example.com', 'secret-pass');

        $response = $this->assertContract($this->customerApi('POST', 'login', ['email' => ' SARA.ALI@example.com ', 'password' => 'secret-pass'])->assertOk(), 'session');
        $response->assertJsonPath('created', false);

        $this->assertSame(1, CustomerToken::where('tenant_id', $this->tenant->id)->count());
        $this->customerApi('GET', 'profile', token: $response->json('token'))->assertOk();
    }

    public function test_wrong_password_or_unknown_email_is_invalid_credentials(): void
    {
        $this->store->seedCustomer('sara.ali@example.com', 'secret-pass');

        $this->assertError($this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'wrong-pass']), 401, 'invalid_credentials')
            ->assertJsonPath('message', 'The email or password is incorrect.');
        $this->assertError($this->customerApi('POST', 'login', ['email' => 'nobody@example.com', 'password' => 'secret-pass']), 401, 'invalid_credentials');
        $this->assertSame(0, CustomerToken::count());
    }

    public function test_the_token_is_stored_hashed_and_the_store_session_encrypted(): void
    {
        $this->store->seedCustomer('sara.ali@example.com', 'secret-pass');
        $token = $this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass'])->json('token');

        $row = (array) DB::table('customer_tokens')->first();

        $this->assertSame(hash('sha256', $token), $row['token_hash']);
        $this->assertStringNotContainsString($token, json_encode($row));
        $this->assertStringNotContainsString('fake-session-', $row['platform_token']);
        $this->assertStringStartsWith('fake-session-', CustomerToken::first()->platform_token);
    }

    public function test_renew_issues_a_new_token_and_revokes_the_old_one(): void
    {
        [$token] = $this->signIn();

        $response = $this->assertContract($this->customerApi('POST', 'token/renew', token: $token)->assertOk(), 'session');

        $this->assertNotSame($token, $response->json('token'));
        $this->assertTrue(now()->addDays(27)->lt($response->json('expires_at')));
        $this->assertError($this->customerApi('GET', 'profile', token: $token), 401, 'token_invalid');
        $this->customerApi('GET', 'profile', token: $response->json('token'))->assertOk();
    }

    public function test_renew_when_the_store_dropped_the_session_signs_out(): void
    {
        [$token] = $this->signIn();
        $this->store->sessions = [];

        $this->assertError($this->customerApi('POST', 'token/renew', token: $token), 401, 'token_invalid');
        $this->assertNotNull(CustomerToken::sole()->revoked_at);
    }

    public function test_logout_revokes_the_token_and_ends_the_store_session(): void
    {
        [$token] = $this->signIn();

        $this->assertContract($this->customerApi('POST', 'logout', token: $token)->assertOk(), 'ack')
            ->assertJsonPath('message', 'You\'re signed out.');

        $this->assertSame([], $this->store->sessions);
        $this->assertError($this->customerApi('GET', 'profile', token: $token), 401, 'token_invalid');

        // Again, and with a token that never existed: still signed out.
        $this->assertContract($this->customerApi('POST', 'logout', token: $token)->assertOk(), 'ack');
        $this->assertContract($this->customerApi('POST', 'logout', token: str_repeat('x', 40))->assertOk(), 'ack');
        $this->assertError($this->customerApi('POST', 'logout'), 401, 'token_missing');
    }

    public function test_password_reset_answers_the_same_for_unknown_emails(): void
    {
        $this->store->seedCustomer('sara.ali@example.com');

        $known = $this->assertContract($this->customerApi('POST', 'password/reset', ['email' => 'Sara.Ali@example.com'])->assertStatus(202), 'ack');
        $unknown = $this->assertContract($this->customerApi('POST', 'password/reset', ['email' => 'nobody@example.com'])->assertStatus(202), 'ack');

        $this->assertSame($known->json(), $unknown->json());
        $this->assertSame(['sara.ali@example.com', 'nobody@example.com'], $this->store->passwordResets);
        $this->assertError($this->customerApi('POST', 'password/reset', ['email' => 'nope']), 422, 'validation_failed');
    }

    public function test_signed_in_routes_need_a_valid_token(): void
    {
        $this->assertError($this->customerApi('GET', 'profile'), 401, 'token_missing')->assertJsonPath('message', 'Sign in to continue.');
        $this->assertError($this->customerApi('GET', 'profile', headers: ['Accept-Language' => 'ar']), 401, 'token_missing')->assertJsonPath('message', 'سجّل الدخول للمتابعة.');
        $this->assertError($this->customerApi('GET', 'profile', token: 'not a token'), 401, 'token_invalid');
        $this->assertError($this->customerApi('GET', 'profile', token: str_repeat('a', 64)), 401, 'token_invalid');
    }

    public function test_an_expired_token_is_invalid(): void
    {
        [$token] = $this->signIn();
        CustomerToken::query()->update(['expires_at' => now()->subMinute()]);

        $this->assertError($this->customerApi('GET', 'profile', token: $token), 401, 'token_invalid');
    }

    public function test_a_session_the_store_dropped_is_revoked(): void
    {
        [$token] = $this->signIn();
        $this->store->sessions = [];

        $this->assertError($this->customerApi('GET', 'addresses', token: $token), 401, 'token_invalid');
        $this->assertNotNull(CustomerToken::sole()->revoked_at);
    }

    public function test_store_outage_is_store_unavailable(): void
    {
        $this->store->customersDown = true;

        $this->assertError($this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass']), 503, 'store_unavailable');
    }

    public function test_a_missing_app_key_is_client_not_found(): void
    {
        $this->assertError($this->postJson('/api/v1/customer/login', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass']), 404, 'client_not_found');
        $this->assertError($this->getJson('/api/v1/customer/profile', ['X-Customer-Token' => str_repeat('a', 64)]), 404, 'client_not_found');
    }
}
