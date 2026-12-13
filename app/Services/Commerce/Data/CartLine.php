<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

final readonly class CartLine implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $id,
        public int $quantity,
        public Variant $variant,
        public string $productId,
        public string $productTitle,
        public ?string $productSlug = null,
        public ?Money $total = null,
        public ?Image $productImage = null,
    ) {}
}
