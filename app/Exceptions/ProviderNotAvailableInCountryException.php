<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Card 9.5: a payment provider the client doesn't show in the session's country ("Show in" on the
 * provider). Without a provider: none of the client's switched-on providers is shown there. The session
 * refusal (contracts/checkout/v1/session_error) also carries the session currency.
 */
class ProviderNotAvailableInCountryException extends RuntimeException
{
    public const CODE = 'provider_not_available_in_country';

    public function __construct(
        public readonly string $country,
        public readonly ?string $provider = null,
        public readonly ?string $currency = null,
    ) {
        parent::__construct($provider === null ? "No payment method is available in {$country}." : "{$provider} is not available in {$country}.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponse(): array
    {
        return array_filter([
            'ok' => false,
            'error' => self::CODE,
            'message' => $this->getMessage(),
            'country' => $this->country,
            'currency' => $this->currency,
        ], fn ($value) => $value !== null);
    }
}
