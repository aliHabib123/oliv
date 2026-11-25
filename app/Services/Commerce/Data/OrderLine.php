<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

final readonly class OrderLine implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $title,
        public int $quantity,
        public ?Money $total = null,
        public ?string $variantTitle = null,
        public ?string $sku = null,
        public ?string $variantId = null,
    ) {}
}
