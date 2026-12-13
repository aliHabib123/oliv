<?php

namespace App\Services\Commerce\Data;

final readonly class CustomerSignup
{
    public function __construct(
        public string $email,
        public string $password,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $phone = null,
        public bool $acceptsMarketing = false,
    ) {}
}
