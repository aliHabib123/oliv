<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The basket is below the client's minimum order (app_configurations.config
 * checkout.minimum_order_amount). Amounts are minor units of $currency.
 */
class MinimumOrderNotMetException extends RuntimeException
{
    public const CODE = 'minimum_order_not_met';

    public function __construct(
        public readonly int $minimumAmount,
        public readonly int $subtotalAmount,
        public readonly string $currency,
    ) {
        parent::__construct("Order subtotal {$subtotalAmount} {$currency} (minor units) is below the minimum order of {$minimumAmount}.");
    }

    /**
     * @return array<string, mixed>
     */
    public function toResponse(): array
    {
        return [
            'ok' => false,
            'error' => self::CODE,
            'message' => 'The basket is below the minimum order amount.',
            'minimum_order_amount' => $this->minimumAmount,
            'subtotal_amount' => $this->subtotalAmount,
            'currency' => $this->currency,
        ];
    }
}
