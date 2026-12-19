<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Card 9.1: a checkout session in a currency the client can't take: none of the client's countries
 * pays in it, or none of its payment providers takes it (PaymentGatewayType::supportedCurrencies()).
 */
class CurrencyNotSupportedException extends RuntimeException
{
    public const CODE = 'currency_not_supported';

    public function __construct(
        public readonly string $currency,
    ) {
        parent::__construct("Checkout is not available in {$currency}.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponse(): array
    {
        return [
            'ok' => false,
            'error' => self::CODE,
            'message' => "Checkout is not available in {$this->currency}.",
            'currency' => $this->currency,
        ];
    }
}
