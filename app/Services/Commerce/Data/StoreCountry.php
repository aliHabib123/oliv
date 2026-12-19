<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Card 9.1: a country the store sells to. `code` is ISO 3166-1 alpha-2 (uppercase), `name` is in the
 * context language, `currency` is the ISO 4217 code shoppers there pay in and `currencySymbol` its
 * symbol as the store shows it (e.g. "د.إ", "$").
 */
final readonly class StoreCountry implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $code,
        public string $name,
        public string $currency,
        public ?string $currencySymbol = null,
    ) {}
}
