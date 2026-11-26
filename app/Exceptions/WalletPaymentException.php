<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A wallet payment (POST /v1/checkout/wallet-pay) that did not go through; $error is the
 * contract's error code (contracts/checkout/v1/error.schema.json).
 */
class WalletPaymentException extends RuntimeException
{
    public const RETRY_AFTER_SECONDS = 5;

    public function __construct(
        public readonly string $error,
        string $message,
        public readonly int $status,
        public readonly ?int $retryAfter = null,
        public readonly ?string $currentStatus = null,
    ) {
        parent::__construct($message);
    }

    public static function declined(): self
    {
        return new self('payment_declined', 'The payment was declined. Try another card or payment method.', 402);
    }

    public static function unavailable(int $retryAfter = self::RETRY_AFTER_SECONDS): self
    {
        return new self('psp_unavailable', 'The payment provider could not be reached. Try again shortly.', 503, retryAfter: max(1, $retryAfter));
    }

    public static function pspError(): self
    {
        return new self('psp_error', 'The payment could not be processed. Please contact the store.', 502);
    }

    public static function inProgress(): self
    {
        return new self('payment_in_progress', 'A payment for this checkout is already being processed.', 409, retryAfter: self::RETRY_AFTER_SECONDS);
    }

    public static function otherPaymentPending(): self
    {
        return new self('payment_in_progress', 'Another payment is already on this checkout. Confirm it or start a new checkout.', 409);
    }

    public static function sessionExpiring(): self
    {
        return new self('session_expiring', 'This checkout is about to expire. Start a new checkout.', 409);
    }

    public static function notPayable(string $currentStatus): self
    {
        return new self('session_not_payable', 'This checkout can no longer be paid. Start a new checkout.', 409, currentStatus: $currentStatus);
    }

    public function toResponse(): array
    {
        return array_filter([
            'ok' => false,
            'error' => $this->error,
            'message' => $this->getMessage(),
            'retry_after' => $this->retryAfter,
            'current_status' => $this->currentStatus,
        ], fn ($value) => $value !== null);
    }
}
