<?php

namespace App\Services\Commerce\Data;

use Carbon\CarbonImmutable;

/**
 * The platform's session for a signed-in shopper. `token` is the platform's own
 * secret: it is stored encrypted and never sent to the app.
 */
final readonly class CustomerAccess
{
    public function __construct(
        public string $token,
        public ?CarbonImmutable $expiresAt = null,
    ) {}
}
