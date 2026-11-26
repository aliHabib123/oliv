<?php

namespace App\Casts;

use App\Support\CurrencyExponent;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A decimal amount (stored with 3 decimals) read back with exactly the decimals of the row's
 * currency: "10.50" AED, "10.500" KWD.
 *
 * @implements CastsAttributes<string, string|int|float>
 */
class CurrencyAmount implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return CurrencyExponent::format($value, (string) ($attributes['currency'] ?? ''));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_float($value) ? number_format($value, 3, '.', '') : (string) $value;
    }
}
