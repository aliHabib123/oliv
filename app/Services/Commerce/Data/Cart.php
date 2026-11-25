<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A store-side cart. `id` and line ids are opaque (see Product).
 */
final readonly class Cart implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<CartLine>  $lines
     */
    public function __construct(
        public string $id,
        public array $lines = [],
        public int $totalQuantity = 0,
        public ?Money $subtotal = null,
        public ?Money $total = null,
    ) {}
}
