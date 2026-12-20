<?php

namespace App\Enums;

use App\Models\PlatformSetting;

/**
 * How the sign-up page (/subscriptions) lays out its plans, chosen by staff on the Sign-up page
 * settings so they can try both: side by side in columns (the default), or one full-width row each.
 */
enum PlanLayout: string
{
    case Columns = 'columns';
    case Rows = 'rows';

    public const SETTING = 'sign_up.plan_layout';

    public const DEFAULT = self::Columns;

    /** The layout staff chose, or the default. */
    public static function current(): self
    {
        return self::tryFrom((string) PlatformSetting::value(self::SETTING)) ?? self::DEFAULT;
    }

    public function label(): string
    {
        return match ($this) {
            self::Columns => 'Side by side',
            self::Rows => 'One per row',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Columns => 'Each plan is a column, next to the others; what it includes is listed under its price.',
            self::Rows => 'Each plan is a full-width row: name, price and button on the left, what it includes on the right.',
        };
    }
}
