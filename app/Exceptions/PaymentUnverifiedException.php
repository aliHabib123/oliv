<?php

namespace App\Exceptions;

/**
 * The PSP reports a payment paid but its answer can't prove it is this session's (card 3.12): no
 * amount to compare, or an APS answer for another merchant reference. Not paid, not declined: asked
 * again, and handed to staff (psp_answer_unclear) if it stays so.
 */
class PaymentUnverifiedException extends PspApiException
{
    public function __construct(string $pspType, string $message)
    {
        parent::__construct($pspType, $message);
    }
}
