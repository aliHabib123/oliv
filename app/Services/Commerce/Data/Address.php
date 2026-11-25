<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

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
    ) {}
}
