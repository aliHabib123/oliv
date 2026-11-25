<?php

namespace App\Services\Commerce\Data;

/**
 * A new quantity for an existing cart line.
 */
final readonly class CartLineUpdate
{
    public function __construct(
        public string $lineId,
        public int $quantity,
    ) {}
}
