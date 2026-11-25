<?php

namespace App\Services\Home;

use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\RateLimitedException;
use App\Services\Commerce\Exceptions\UnauthorizedException;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Support\StoreTimeout;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A per-client "store down" flag for reads made for the home screen (/v1/home grids) and the
 * portal editor (live counts, phone preview). After a failed store read nothing calls that
 * client's store for DOWN_SECONDS; the failure is logged once per window. Successful reads
 * are cached by CachingCommerceProvider, failures are not, hence this flag.
 *
 * Only availability errors raise the flag (failed()); a read that fails for its own reasons,
 * e.g. a rail on a deleted collection or a stale id, only fails that read.
 */
final class HomeStoreHealth
{
    public const DOWN_SECONDS = 60;

    /** HTTP timeout for these reads, shorter than the store services' default. */
    public const TIMEOUT_SECONDS = 8;

    public static function isDown(int $tenantId): bool
    {
        return Cache::has(self::key($tenantId));
    }

    public static function markDown(int $tenantId, \Throwable|string $reason, array $context = []): void
    {
        Cache::put(self::key($tenantId), true, self::DOWN_SECONDS);

        if (Cache::add(self::key($tenantId).':logged', true, self::DOWN_SECONDS)) {
            Log::warning('Home screen: client store unavailable, not called again for '.self::DOWN_SECONDS.' s', [
                'tenant_id' => $tenantId,
                ...$context,
                'error' => $reason instanceof \Throwable ? $reason->getMessage() : $reason,
            ]);
        }
    }

    /**
     * Handles a failed home read: flags the store down for availability errors and returns
     * true; anything else is logged and returns false, leaving the flag alone.
     */
    public static function failed(int $tenantId, \Throwable $exception, array $context = []): bool
    {
        if (self::isOutage($exception)) {
            self::markDown($tenantId, $exception, $context);

            return true;
        }

        Log::log($exception instanceof CommerceException ? 'info' : 'warning', 'Home screen: store read failed, store not flagged', [
            'tenant_id' => $tenantId,
            ...$context,
            'exception' => $exception::class,
            'error' => $exception->getMessage(),
        ]);

        return false;
    }

    /**
     * The store can't be reached or won't answer: down, rate limited, credentials rejected,
     * or a connection error / timeout (also when wrapped, e.g. Admin API errors).
     */
    public static function isOutage(\Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof UnavailableException
                || $cause instanceof RateLimitedException
                || $cause instanceof UnauthorizedException
                || $cause instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs a store read with the short timeout.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function read(callable $read): mixed
    {
        return StoreTimeout::during(self::TIMEOUT_SECONDS, $read);
    }

    private static function key(int $tenantId): string
    {
        return "home_store_down:{$tenantId}";
    }
}
