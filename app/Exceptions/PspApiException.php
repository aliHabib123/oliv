<?php

namespace App\Exceptions;

use RuntimeException;

class PspApiException extends RuntimeException
{
    public function __construct(
        public readonly string $pspType,
        string $message,
        public readonly ?array $responseData = null,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct("[{$pspType}] {$message}", $code, $previous);
    }

    /**
     * Connection errors, timeouts and PSP 5xx/408/429 answers: worth retrying. Pass the PSP's HTTP status as $code.
     */
    public function isTransient(): bool
    {
        return $this->getPrevious() !== null
            || $this->getCode() >= 500
            || in_array($this->getCode(), [408, 429], true);
    }
}
