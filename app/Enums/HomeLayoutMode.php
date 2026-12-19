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

    /** What the client chose (the editor follows it): their choice, else the default of their industry. */
    public static function for(Tenant $tenant, ?Theme $theme): self
    {
        return $tenant->home_layout_mode ?? $theme?->default_home_layout_mode ?? self::FALLBACK;
    }

    /**
     * Card 8.8: what shoppers see (/v1/home `home_layout`). A switch made in the portal stays a draft
     * until the client publishes the new layout: until then tenants.published_home_layout_mode holds the
     * layout shoppers had (App\Services\Home\HomeLayoutSwitch). Without one, shoppers see the choice.
     */
    public static function served(Tenant $tenant, ?Theme $theme): self
    {
        return $tenant->published_home_layout_mode ?? self::for($tenant, $theme);
    }

    /** "One Home screen" / "A Home screen for each top-level category", for sentences about the layout. */
    public function label(): string
    {
        return match ($this) {
            self::Single => 'one Home screen for everyone',
            self::PerCategory => 'a Home screen for each top-level category',
        };
    }
}
