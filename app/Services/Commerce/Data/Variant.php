<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A purchasable variant. `id` is the opaque id passed to cart and checkout.
 * `quantityAvailable` is null when the store doesn't expose stock levels.
 * `packSize` is a display string ("1 kg"): the variant's own, else the product's
 * `pack_size` attribute.
 */
final readonly class Variant implements Arrayable
{
    use SerializesData;

    /**
     * @param  array<string, string>  $options  option name => selected value
     */
    public function __construct(
        public string $id,
        public string $title,
        public Money $price,
        public bool $available = true,
        public ?Money $compareAtPrice = null,
        public ?string $sku = null,
        public array $options = [],
        public ?Image $image = null,
        public ?int $quantityAvailable = null,
        public ?string $packSize = null,
    ) {}

    private function mapProperties(): array
    {
        return ['options'];
    }
}
