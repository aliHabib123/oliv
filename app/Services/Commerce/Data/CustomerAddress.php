<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A shopper's saved address. Keys match checkout's shipping_address: `province` is the
 * free-text area or district, `provinceCode` the ISO 3166-2 subdivision part (e.g. DU),
 * `countryCode` ISO 3166-1 alpha-2.
 */
final readonly class CustomerAddress implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $id,
        public bool $isDefault,
        public string $firstName,
        public string $lastName,
        public string $address1,
        public ?string $address2,
        public string $city,
        public ?string $province,
        public ?string $provinceCode,
        public string $countryCode,
        public ?string $zip,
        public ?string $phone,
    ) {}
}
