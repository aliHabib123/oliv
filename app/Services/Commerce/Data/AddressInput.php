<?php

namespace App\Services\Commerce\Data;

/**
 * A saved address to create or replace (same fields as CustomerAddress, without id).
 */
final readonly class AddressInput
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $address1,
        public string $city,
        public string $countryCode,
        public ?string $address2 = null,
        public ?string $province = null,
        public ?string $provinceCode = null,
        public ?string $zip = null,
        public ?string $phone = null,
    ) {}
}
