<?php

namespace App\Enums;

/**
 * Card 7.2: how an add-on is charged. Recurring add-ons are billed with the plan every month or
 * year; one-time add-ons ("extras") are charged once, per purchase.
 */
enum AddonBillingType: string
{
    case Recurring = 'recurring';
    case OneTime = 'one_time';

    public function label(): string
    {
        return match ($this) {
            self::Recurring => 'Recurring (with the plan)',
            self::OneTime => 'One-time (extra)',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $type) => [$type->value => $type->label()])->all();
    }
}
