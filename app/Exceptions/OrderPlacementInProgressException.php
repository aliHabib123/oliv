<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Another request or job is placing the store order for this checkout session.
 */
class OrderPlacementInProgressException extends RuntimeException
{
    public function __construct(public readonly string $sessionUuid)
    {
        parent::__construct("Order placement already in progress for session {$sessionUuid}.");
    }
}
