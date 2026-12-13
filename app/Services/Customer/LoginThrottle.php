<?php

namespace App\Services\Customer;

use App\Models\Tenant;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Password guesses per client, on top of the per-IP login limiter: failed logins per email
 * across every IP (`login_per_email` an hour), and current-password checks (profile
 * password change, account deletion) per customer (`password_check` a minute), which also
 * count as failed logins for the customer's email when wrong. Keyed on the customer, not
 * the token, so renewing the token doesn't reset the count.
 */
class LoginThrottle
{
    /**
     * Seconds until a login for this email may be tried again, or null when it may now.
     */
    public function loginBlocked(Tenant $tenant, string $email): ?int
    {
        return $this->blocked($this->emailKey($tenant, $email), $this->config('login_per_email'));
    }

    public function loginFailed(Tenant $tenant, string $email): void
    {
        RateLimiter::hit($this->emailKey($tenant, $email), 3600);
    }

    /**
     * Counts the check and answers how long to wait (null: go ahead).
     */
    public function passwordCheck(Tenant $tenant, string $customerId, string $email): ?int
    {
        $key = 'customer-password-check|'.$tenant->id.'|'.$customerId;

        if ($wait = $this->blocked($key, $this->config('password_check')) ?? $this->loginBlocked($tenant, $email)) {
            return $wait;
        }

        RateLimiter::hit($key, 60);

        return null;
    }

    private function blocked(string $key, int $max): ?int
    {
        return RateLimiter::tooManyAttempts($key, $max) ? max(1, RateLimiter::availableIn($key)) : null;
    }

    private function emailKey(Tenant $tenant, string $email): string
    {
        return 'customer-login-email|'.$tenant->id.'|'.sha1(mb_strtolower(trim($email)));
    }

    private function config(string $name): int
    {
        return (int) config("commerce.customer_rate_limits.{$name}");
    }
}
