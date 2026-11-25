<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Cache keys for a client's home screen tabs (/v1/home-layout and /v1/home). Keys carry a
 * per-tenant generation, so forgetTenant() drops every tab key of that tenant only,
 * on any cache driver (no tags needed).
 *
 * The namespace is home_tab:* (it was home_layout:* before card 2.3). Old keys are never
 * read again and expire after TTL; the old home_layout_generation:* keys are orphaned but
 * harmless (nothing reads them). A fresh namespace starts at generation 0 with no entries,
 * so the first request after deploy always rebuilds from the database.
 */
class HomeTabCache
{
    public const TTL = 300;

    /**
     * @param  int|null  $tabId  Matched category tab; null = the default tab (or the tenant fallback).
     */
    public static function key(int $tenantId, string $variant, ?int $tabId = null): string
    {
        return self::prefix($tenantId).":{$variant}:".($tabId ?? 'default');
    }

    /**
     * Id of the client's active tab for a category handle, or null when there is none
     * (callers then use the default tab). Unknown handles never get a cache entry of their own.
     */
    public static function categoryTabId(int $tenantId, ?string $categoryHandle): ?int
    {
        if ($categoryHandle === null || $categoryHandle === '') {
            return null;
        }

        $ids = Cache::remember(self::prefix($tenantId).':category_tabs', self::TTL, fn () => HomeTab::where('tenant_id', $tenantId)
            ->whereNotNull('category_handle')
            ->active()
            ->orderByDesc('id')
            ->pluck('id', 'category_handle')
            ->all());

        return $ids[$categoryHandle] ?? null;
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

        return "home_tab:{$tenantId}:{$generation}";
    }

    private static function generationKey(int $tenantId): string
    {
        return "home_tab_generation:{$tenantId}";
    }
}
