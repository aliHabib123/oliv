<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Card 9.1: the countries the store sells to, in the store's order, and its default country
 * (ISO 3166-1 alpha-2), which is one of them when the platform says.
 */
final readonly class StoreMarkets implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<StoreCountry>  $countries
     */
    public function __construct(
        public array $countries,
        public ?string $defaultCountry = null,
    ) {}
}
