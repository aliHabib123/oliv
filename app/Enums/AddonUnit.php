<?php

namespace App\Enums;

/**
 * Card 7.2: what one unit of a one-time add-on is. "Once" is bought one at a time; "hour" is
 * bought by the number of hours.
 */
enum AddonUnit: string
{
    case Once = 'once';
    case Hour = 'hour';

    public function label(): string
    {
        return match ($this) {
            self::Once => 'Once',
            self::Hour => 'Per hour',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $unit) => [$unit->value => $unit->label()])->all();
    }
}
