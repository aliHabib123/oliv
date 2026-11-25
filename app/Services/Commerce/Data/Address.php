<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A postal address on an order. `province` and `country` are names as the store
 * shows them; `provinceCode` (ISO 3166-2 subdivision part) and `countryCode`
 * (ISO 3166-1 alpha-2) are codes; `area` is the free-text area or district.
 */
final readonly class Address implements Arrayable
{
    use SerializesData;

    public function __construct(
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $address1 = null,
        public ?string $address2 = null,
        public ?string $city = null,
        public ?string $province = null,
        public ?string $country = null,
        public ?string $postalCode = null,
        public ?string $phone = null,
        public ?string $provinceCode = null,
        public ?string $countryCode = null,
        public ?string $area = null,
    ) {}
}
