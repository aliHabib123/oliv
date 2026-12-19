<?php

namespace App\Services\Commerce\Data;

use Carbon\CarbonImmutable;

/**
 * The platform's session for a signed-in shopper. `token` is the platform's own
 * secret: it is stored encrypted and never sent to the app. Card 8.12: `created` is true
 * when the shopper's account was created by this sign-in (Google, Apple or the store's own
 * sign-in page), so the app can tell a sign-up from a sign-in.
 */
final readonly class CustomerAccess
{
    public function __construct(
        public string $token,
        public ?CarbonImmutable $expiresAt = null,
        public bool $created = false,
    ) {}
}
