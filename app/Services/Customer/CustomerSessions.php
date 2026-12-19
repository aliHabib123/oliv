<?php

namespace App\Services\Customer;

use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * The tokens YottoCode gives signed-in shoppers (X-Customer-Token). Each one maps to
 * the store platform's own session, which stays on the server. Tokens only resolve
 * for the client that issued them.
 */
class CustomerSessions
{
    /** Header-safe, as customer/v1 common.schema.json#/$defs/customer_token requires. */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9._~+\/=-]{20,512}$/';

    /** Lifetime when the platform's session has no expiry of its own. */
    public const DEFAULT_TTL_DAYS = 30;

    /**
     * How often a token's store session is checked again (and last_used_at refreshed), so a
     * session the store ended also ends ours on routes that never call the store.
     */
    private const RECHECK_SECONDS = 300;

    /** Card 8.12: longer than the slowest store refresh (its HTTP calls time out well before). */
    private const REFRESH_LOCK_SECONDS = 60;

    /** How long a request waits for another one refreshing the same session. */
    public static int $refreshWaitSeconds = 10;

    public function __construct(private CommerceManager $commerce) {}

    /**
     * @return array{string, CustomerToken} the token for the app, and its record
     */
    public function issue(Tenant $tenant, string $customerId, CustomerAccess $access, string $signIn = CustomerToken::SIGN_IN_PASSWORD): array
    {
        $token = Str::random(64);

        $record = CustomerToken::create([
            'tenant_id' => $tenant->id,
            'token_hash' => self::hash($token),
            'customer_id' => $customerId,
            'sign_in' => $signIn,
            'platform_token' => $access->token,
            'expires_at' => $access->expiresAt ?? now()->addDays(self::DEFAULT_TTL_DAYS),
            'last_used_at' => now(),
        ]);

        return [$token, $record];
    }

    /**
     * The client's active session for this token, or null (unknown, expired, revoked,
     * issued by another client, or no longer accepted by the store, which revokes it).
     * When the store can't be reached the session is kept and checked on the next use.
     */
    public function find(Tenant $tenant, string $token): ?CustomerToken
    {
        if (! preg_match(self::TOKEN_PATTERN, $token)) {
            return null;
        }

        $record = CustomerToken::query()
            ->where('tenant_id', $tenant->id)
            ->where('token_hash', self::hash($token))
            ->active()
            ->first();

        // Only the store's own sign-in leaves short-lived store credentials in the session.
        if ($record?->sign_in === CustomerToken::SIGN_IN_STORE && $this->refreshDue($tenant, $record)) {
            try {
                $record = $this->refreshPlatformToken($tenant, $record);
            } catch (LockTimeoutException) {
                // Another request is still refreshing it: keep the session, as when the store can't be reached.
                return $record;
            }
        }

        if (! $record || ($record->last_used_at && $record->last_used_at->gte(now()->subSeconds(self::RECHECK_SECONDS)))) {
            return $record;
        }

        try {
            $customer = $this->commerce->forTenant($tenant)->customer($record->platform_token);
        } catch (CommerceException) {
            return $record;
        }

        if ($customer?->id !== $record->customer_id) {
            $this->revoke($record);

            return null;
        }

        $record->forceFill(['last_used_at' => now()])->saveQuietly();

        return $record;
    }

    /**
     * Card 8.12: when the store's credentials in the session have expired (a store sign-in's access
     * token lasts about an hour), get fresh ones and keep them, once per session even when requests
     * arrive together (refresh tokens can be single-use). Null when the store no longer accepts the
     * session, which revokes it; kept as it is when the store can't be reached.
     */
    private function refreshPlatformToken(Tenant $tenant, CustomerToken $record): ?CustomerToken
    {
        return Cache::lock("customer-token:{$tenant->id}:{$record->id}:refresh", self::REFRESH_LOCK_SECONDS)->block(self::$refreshWaitSeconds, function () use ($tenant, $record): ?CustomerToken {
            // Another request may have refreshed it while this one waited.
            $current = $record->fresh();

            if (! $current || $current->revoked_at !== null) {
                return null;
            }

            if (! $this->refreshDue($tenant, $current)) {
                return $current;
            }

            try {
                $fresh = $this->commerce->forTenant($tenant)->refreshedCustomerToken($current->platform_token);
            } catch (InvalidCustomerTokenException) {
                $this->revoke($current);

                return null;
            } catch (CommerceException) {
                return $current;
            }

            if ($fresh === null) {
                return $current;
            }

            // Only onto a session still live: a logout during the refresh keeps it empty.
            $saved = CustomerToken::query()->whereKey($current->id)->whereNull('revoked_at')
                ->update(['platform_token' => Crypt::encryptString($fresh)]);

            if ($saved === 0) {
                return null;
            }

            $current->platform_token = $fresh;
            $current->syncOriginalAttribute('platform_token');

            return $current;
        });
    }

    private function refreshDue(Tenant $tenant, CustomerToken $record): bool
    {
        return $this->commerce->forTenant($tenant)->customerTokenRefreshDue($record->platform_token);
    }

    /**
     * End one session; devices registered with it stop getting the shopper's pushes. The store's
     * credentials in it are dropped (card 8.12).
     */
    public function revoke(CustomerToken $token): void
    {
        $token->forceFill(['revoked_at' => now(), 'platform_token' => null])->save();

        self::unlinkDevices(DeviceToken::where('customer_token_id', $token->id));
    }

    /**
     * Swap a session for its renewal: devices registered with the old one stay linked.
     */
    public function replace(CustomerToken $old, CustomerToken $new): void
    {
        DeviceToken::where('customer_token_id', $old->id)
            ->where('customer_id', $new->customer_id)
            ->update(['customer_token_id' => $new->id]);

        $this->revoke($old);
    }

    /**
     * Every session of one shopper of one client, and every device linked to them.
     */
    public function revokeAll(Tenant $tenant, string $customerId): void
    {
        CustomerToken::query()
            ->where('tenant_id', $tenant->id)
            ->where('customer_id', $customerId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'platform_token' => null]);

        self::unlinkDevices(DeviceToken::where('tenant_id', $tenant->id)->where('customer_id', $customerId));
    }

    private static function unlinkDevices(Builder $devices): void
    {
        $devices->update(['customer_id' => null, 'customer_token_id' => null]);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
