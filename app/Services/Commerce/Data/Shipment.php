<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A shipment (fulfillment) of an order. `status` is the platform's shipment status,
 * lowercased (e.g. "success", "cancelled"). Dates are ISO 8601 strings.
 */
final readonly class Shipment implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<Tracking>  $tracking
     * @param  list<ShipmentItem>  $items
     */
    public function __construct(
        public string $id,
        public string $status,
        public array $tracking = [],
        public array $items = [],
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public ?string $deliveredAt = null,
        public ?string $estimatedDeliveryAt = null,
    ) {}
}
