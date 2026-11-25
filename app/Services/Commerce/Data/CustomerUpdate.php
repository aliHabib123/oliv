<?php

namespace App\Services\Commerce\Data;

/**
 * A partial profile update: null leaves a field as it is, except that
 * `removePhone` clears the phone.
 */
final readonly class CustomerUpdate
{
    public function __construct(
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $email = null,
        public ?string $phone = null,
        public bool $removePhone = false,
        public ?bool $acceptsMarketing = null,
        public ?string $password = null,
    ) {}
}
