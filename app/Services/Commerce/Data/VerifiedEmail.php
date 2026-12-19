<?php

namespace App\Services\Commerce\Data;

/**
 * Card 8.12 path 2: a shopper whose email Google or Apple confirmed (we checked the ID token).
 * Names are what the provider sent, if anything (Apple sends them only the first time).
 */
final readonly class VerifiedEmail
{
    public function __construct(
        public string $email,
        public ?string $firstName = null,
        public ?string $lastName = null,
    ) {}
}
