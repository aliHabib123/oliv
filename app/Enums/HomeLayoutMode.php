<?php

namespace App\Enums;

use App\Models\Tenant;
use App\Models\Theme;

/**
 * Card 8.7: one Home screen for everyone, or a Home screen per top-level category that shoppers
 * switch with tabs at the top. Served as `home_layout` in /v1/home (contracts/home/v2).
 *
 * The client's choice is `tenants.home_layout_mode` (null until they choose); until then the
 * industry's default, `themes.default_home_layout_mode`, applies (Fashion per category, Grocery single).
 */
enum HomeLayoutMode: string
{
    case Single = 'single';
    case PerCategory = 'per_category';

    /** For an industry with no default set (a theme staff added). */
    public const FALLBACK = self::Single;

    /** What the client's app shows: their choice, else the default of their industry. */
    public static function for(Tenant $tenant, ?Theme $theme): self
    {
        return $tenant->home_layout_mode ?? $theme?->default_home_layout_mode ?? self::FALLBACK;
    }
}
