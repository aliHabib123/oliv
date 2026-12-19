<?php

namespace App\Services\SignIn;

use RuntimeException;
use Throwable;

/**
 * Card 8.12: a Google or Apple ID token we don't accept. `reason` (signature, issuer, audience,
 * nonce) is for logs only; the shopper gets invalid_credentials.
 */
class InvalidSocialTokenException extends RuntimeException
{
    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct("ID token refused: {$reason}.", 0, $previous);
    }
}
