<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * An order line in a shipment; `quantity` is how many of that line this shipment holds.
 */
final readonly class ShipmentItem implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $title,
        public int $quantity,
    ) {}
}
