<?php

namespace App\Rules;

use App\Support\CurrencyExponent;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** No more decimals than the currency's ISO 4217 exponent: "10.505" is a KWD amount, not an AED one. */
class AmountFitsCurrency implements ValidationRule
{
    public function __construct(
        private mixed $currency,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($this->currency) || ! is_scalar($value) || is_bool($value)) {
            return;
        }

        if (! CurrencyExponent::fits((string) $value, $this->currency)) {
            $fail('The :attribute has more decimals than '.strtoupper($this->currency).' allows ('.CurrencyExponent::for($this->currency).').');
        }
    }
}
