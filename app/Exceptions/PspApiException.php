<?php

namespace App\Exceptions;

use RuntimeException;

class PspApiException extends RuntimeException
{
    /** The PSP reported a temporary failure on its side (e.g. APS "technical problem"): retry. */
    public const SYSTEM_ERROR = 'system_error';

    /** The PSP refused our credentials or signature: staff must fix the gateway. */
    public const CREDENTIALS_REJECTED = 'credentials_rejected';

    public function __construct(
        public readonly string $pspType,
        string $message,
        public readonly ?array $responseData = null,
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $reason = null,
    ) {
        parent::__construct("[{$pspType}] {$message}", $code, $previous);
    }

    /**
     * Connection errors, timeouts, PSP 5xx/408/429 answers and PSP system errors: worth retrying. Pass the PSP's HTTP status as $code.
     */
    public function isTransient(): bool
    {
        return $this->getPrevious() !== null
            || $this->getCode() >= 500
            || in_array($this->getCode(), [408, 429], true)
            || $this->reason === self::SYSTEM_ERROR;
    }

    public function credentialsRejected(): bool
    {
        return $this->reason === self::CREDENTIALS_REJECTED
            || in_array($this->getCode(), [401, 403], true);
    }
}
