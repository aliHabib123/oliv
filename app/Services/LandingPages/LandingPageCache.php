<?php

namespace App\Services\LandingPages;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Cache keys for a client's landing pages (/v1/landing-pages/{handle}). Keys carry a per-tenant
 * generation, so forgetTenant() drops every landing page key of that tenant only, on any cache
 * driver, like HomeTabCache. Bumped when a page's published content, status or handle changes,
 * and when the client's theme changes (widgets follow its section rules).
 */
class LandingPageCache
{
    public const TTL = 300;

    public static function key(int $tenantId, string $handle): string
    {
        return self::prefix($tenantId).':page:'.$handle;
    }

    /**
     * True once per cache generation for the given notice, so serve-time warnings are not logged on every request.
     */
    public static function firstNotice(int $tenantId, string $notice): bool
    {
        return Cache::add(self::prefix($tenantId).':notice:'.sha1($notice), true, self::TTL);
    }

    public static function forgetTenant(int $tenantId): void
    {
        Cache::forever(self::generationKey($tenantId), Str::random(12));
    }

    private static function prefix(int $tenantId): string
    {
        $generation = Cache::get(self::generationKey($tenantId), '0');

        return "landing_page:{$tenantId}:{$generation}";
    }

    private static function generationKey(int $tenantId): string
    {
        return "landing_page_generation:{$tenantId}";
    }
}
