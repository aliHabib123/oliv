<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The PSP reports a paid amount or currency other than the checkout session's (card 3.12): the
 * session is flagged amount_mismatch for staff and gets no store order.
 */
class PaymentAmountMismatchException extends RuntimeException
{
    public function __construct(public readonly string $sessionUuid)
    {
        parent::__construct("Paid amount does not match checkout session {$sessionUuid}.");
    }
}
