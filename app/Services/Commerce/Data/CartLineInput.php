<?php

namespace App\Services\Commerce\Data;

/**
 * A variant to add to a cart.
 */
final readonly class CartLineInput
{
    public function __construct(
        public string $variantId,
        public int $quantity = 1,
    ) {}
}
