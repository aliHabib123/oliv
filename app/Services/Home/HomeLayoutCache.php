<?php

namespace App\Services\Home;

use App\Models\HomeLayout;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Cache keys for a client's home screen (/v1/home-layout and /v1/home). Keys carry a
 * per-tenant generation, so forgetTenant() drops every layout key of that tenant only,
 * on any cache driver (no tags needed).
 */
class HomeLayoutCache
{
    public const TTL = 300;

    /**
     * @param  int|null  $layoutId  Matched category layout; null = the default layout (or the tenant fallback).
     */
    public static function key(int $tenantId, string $variant, ?int $layoutId = null): string
    {
        return self::prefix($tenantId).":{$variant}:".($layoutId ?? 'default');
    }

    /**
     * Id of the client's active layout for a category handle, or null when there is none
     * (callers then use the default layout). Unknown handles never get a cache entry of their own.
     */
    public static function categoryLayoutId(int $tenantId, ?string $categoryHandle): ?int
    {
        if ($categoryHandle === null || $categoryHandle === '') {
            return null;
        }

        $ids = Cache::remember(self::prefix($tenantId).':category_layouts', self::TTL, fn () => HomeLayout::where('tenant_id', $tenantId)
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

        return "home_layout:{$tenantId}:{$generation}";
    }

    private static function generationKey(int $tenantId): string
    {
        return "home_layout_generation:{$tenantId}";
    }
}
