<?php

namespace Tests\Feature\Customer;

use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Limits count per client (resolved before throttling, card S1) and answer in the
 * customer/v1 error shape.
 */
class CustomerRateLimitTest extends CustomerApiTestCase
{
    private function login(string $email, array $server = [], ?Tenant $tenant = null)
    {
        return $this->withServerVariables($server + ['REMOTE_ADDR' => '10.0.0.1'])
            ->customerApi('POST', 'login', ['email' => $email, 'password' => 'wrong-pass'], tenant: $tenant);
    }

    public function test_login_is_limited_per_ip_and_email(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertError($this->login('sara.ali@example.com'), 401, 'invalid_credentials');
        }

        $limited = $this->assertError($this->login('SARA.ALI@example.com'), 429, 'rate_limited');
        $this->assertGreaterThan(0, $limited->json('retry_after'));
        $this->assertSame((string) $limited->json('retry_after'), $limited->headers->get('Retry-After'));
        $this->assertSame('Too many attempts. Please try again in a minute.', $limited->json('message'));

        // Another email, another IP or another client has its own count.
        $this->assertError($this->login('layla@example.com'), 401, 'invalid_credentials');
        $this->assertError($this->login('sara.ali@example.com', ['REMOTE_ADDR' => '10.0.0.2']), 401, 'invalid_credentials');
        $this->assertError($this->login('sara.ali@example.com', tenant: $this->otherTenant), 401, 'invalid_credentials');

        Carbon::setTestNow(now()->addMinute()->addSecond());
        $this->assertError($this->login('sara.ali@example.com'), 401, 'invalid_credentials');
    }

    public function test_signup_is_limited_per_ip(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->customerApi('POST', 'signup', ['email' => "user{$i}@example.com", 'password' => 'secret-pass'])->assertCreated();
        }

        $this->assertError($this->customerApi('POST', 'signup', ['email' => 'user9@example.com', 'password' => 'secret-pass'], headers: ['Accept-Language' => 'ar']), 429, 'rate_limited')
            ->assertJsonPath('message', 'محاولات كثيرة جدًا. يرجى المحاولة مرة أخرى بعد دقيقة.');

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->customerApi('POST', 'signup', ['email' => 'user9@example.com', 'password' => 'secret-pass'])->assertCreated();
    }

    private function reset(string $email, string $ip)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->customerApi('POST', 'password/reset', ['email' => $email]);
    }

    public function test_password_reset_is_limited_per_email_and_ip_and_more_loosely_per_email(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->reset('sara.ali@example.com', '10.0.0.1')->assertStatus(202);
        }

        $limited = $this->assertError($this->reset('Sara.Ali@example.com', '10.0.0.1'), 429, 'rate_limited');
        $this->assertGreaterThan(60, $limited->json('retry_after'));

        // Others can't use up the shopper's own allowance from their IP...
        $this->reset('sara.ali@example.com', '10.0.0.9')->assertStatus(202);

        // ...but every IP together gets 10 an hour per email.
        foreach (['10.0.0.2', '10.0.0.2', '10.0.0.2', '10.0.0.3', '10.0.0.3', '10.0.0.3'] as $ip) {
            $this->reset('sara.ali@example.com', $ip)->assertStatus(202);
        }
        $this->assertError($this->reset('sara.ali@example.com', '10.0.0.4'), 429, 'rate_limited');

        $this->reset('layla@example.com', '10.0.0.1')->assertStatus(202);
        $this->assertCount(11, $this->store->passwordResets);
    }

    public function test_a_non_string_email_is_a_validation_error_not_a_crash(): void
    {
        $this->assertError($this->customerApi('POST', 'login', ['email' => ['a@example.com'], 'password' => 'secret-pass']), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['email']]);
        $this->assertError($this->customerApi('POST', 'password/reset', ['email' => ['a@example.com']]), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['email']]);
        $this->assertError($this->customerApi('POST', 'password/reset', ['email' => ['nested' => ['x']]]), 422, 'validation_failed');
    }

    public function test_failed_logins_per_email_are_capped_across_ips(): void
    {
        $this->store->seedCustomer('sara.ali@example.com', 'secret-pass');

        for ($i = 0; $i < 20; $i++) {
            $this->assertError($this->login('sara.ali@example.com', ['REMOTE_ADDR' => '10.1.0.'.$i]), 401, 'invalid_credentials');
        }

        $limited = $this->assertError($this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])
            ->customerApi('POST', 'login', ['email' => 'Sara.Ali@example.com', 'password' => 'secret-pass']), 429, 'rate_limited');
        $this->assertSame((string) $limited->json('retry_after'), $limited->headers->get('Retry-After'));

        // Per client: the same email at another client is unaffected.
        $this->assertError($this->login('sara.ali@example.com', ['REMOTE_ADDR' => '10.2.0.1'], $this->otherTenant), 401, 'invalid_credentials');

        Carbon::setTestNow(now()->addHour()->addSecond());
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1'])
            ->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass'])->assertOk();
    }

    public function test_current_password_checks_are_limited_per_customer_even_across_token_renewals(): void
    {
        [$token] = $this->signIn(password: 'secret-pass');

        for ($i = 0; $i < 5; $i++) {
            $this->assertError($this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => "guess-{$i}"], $token), 422, 'validation_failed');
        }

        $token = $this->customerApi('POST', 'token/renew', token: $token)->assertOk()->json('token');

        $this->assertError($this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => 'secret-pass'], $token), 429, 'rate_limited');
        $this->assertError($this->customerApi('POST', 'delete', ['current_password' => 'secret-pass'], $token), 429, 'rate_limited');
        $this->assertSame([], $this->store->erasureRequests);

        // Other profile changes aren't held back.
        $this->customerApi('POST', 'profile/update', ['first_name' => 'Sara'], $token)->assertOk();
    }

    public function test_wrong_current_passwords_count_as_failed_logins_for_the_email(): void
    {
        [$token] = $this->signIn(password: 'secret-pass');

        for ($i = 0; $i < 4; $i++) {
            Carbon::setTestNow(now()->addMinutes(2));
            $this->assertError($this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => "guess-{$i}"], $token), 422, 'validation_failed');
            $token = $this->customerApi('POST', 'token/renew', token: $token)->json('token');
        }

        for ($i = 0; $i < 16; $i++) {
            $this->login('sara.ali@example.com', ['REMOTE_ADDR' => '10.3.0.'.$i]);
        }

        $this->assertError($this->login('sara.ali@example.com', ['REMOTE_ADDR' => '10.4.0.1']), 429, 'rate_limited');
        $this->assertError($this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => 'secret-pass'], $token), 429, 'rate_limited');
    }

    public function test_every_customer_route_has_a_per_client_limit(): void
    {
        config(['commerce.customer_rate_limits.customer' => 2]);
        [$token] = $this->signIn();

        $this->customerApi('GET', 'wishlist', token: $token)->assertOk();
        $this->customerApi('GET', 'profile', token: $token)->assertOk();
        $this->assertError($this->customerApi('GET', 'wishlist', token: $token), 429, 'rate_limited');

        [$otherToken] = $this->signIn($this->otherTenant);
        $this->customerApi('GET', 'wishlist', token: $otherToken, tenant: $this->otherTenant)->assertOk();
    }
}
