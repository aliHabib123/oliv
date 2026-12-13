<?php

namespace App\Exceptions;

/**
 * The charge request reached (or may have reached) the PSP, but its answer is missing or unclear
 * (timeout, connection lost, PSP 5xx, an answer we can't read). The shopper may have been charged:
 * never treat this as a decline and never charge again before looking the attempt up.
 */
class ChargeOutcomeUnknownException extends PspApiException
{
    /**
     * How long such a charge may still be in flight at the PSP (our 30 s request timeout plus
     * margin). Not finding it at the PSP before then proves nothing.
     */
    public const IN_FLIGHT_SECONDS = 90;

    public static function from(PspApiException $e): self
    {
        return new self($e->pspType, 'Charge outcome unknown: '.$e->getMessage(), null, $e->getCode(), $e);
    }
}
