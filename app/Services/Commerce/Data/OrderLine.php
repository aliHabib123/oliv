<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * `total` is after discounts, `unitPrice` one unit before them. `productId` and
 * `variantId` are null once the product is deleted. `options` is option name => value.
 */
final readonly class OrderLine implements Arrayable
{
    use SerializesData;

    /**
     * @param  array<string, string>  $options
     */
    public function __construct(
        public string $title,
        public int $quantity,
        public ?Money $total = null,
        public ?string $variantTitle = null,
        public ?string $sku = null,
        public ?string $variantId = null,
        public ?string $productId = null,
        public ?Image $image = null,
        public array $options = [],
        public ?Money $unitPrice = null,
    ) {}

    private function mapProperties(): array
    {
        return ['options'];
    }
}
