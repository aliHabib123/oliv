<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * An order in the store. `id` is opaque (see Product); `number` is the
 * human-facing order number shown to shoppers. Dates are ISO 8601 strings.
 * Right after creation only id, number and total are guaranteed.
 * `trackingStatus` follows the shipments unless the provider sets it.
 */
final readonly class Order implements Arrayable
{
    use SerializesData;

    public TrackingStatus $trackingStatus;

    /**
     * @param  list<OrderLine>  $lines
     * @param  list<Shipment>  $shipments
     * @param  Money|null  $discount  total discounts, a positive amount
     * @param  string|null  $paymentMethod  display name, e.g. "Cash on Delivery"
     */
    public function __construct(
        public string $id,
        public ?string $number = null,
        public ?Money $total = null,
        public ?Money $subtotal = null,
        public ?Money $shipping = null,
        public ?Money $tax = null,
        public PaymentStatus $paymentStatus = PaymentStatus::Unknown,
        public FulfillmentStatus $fulfillmentStatus = FulfillmentStatus::Unknown,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $createdAt = null,
        public ?string $cancelledAt = null,
        public ?string $cancelReason = null,
        public ?Address $shippingAddress = null,
        public array $lines = [],
        public array $shipments = [],
        public ?Money $discount = null,
        public ?string $paymentMethod = null,
        public ?Address $billingAddress = null,
        ?TrackingStatus $trackingStatus = null,
    ) {
        $this->trackingStatus = $trackingStatus ?? TrackingStatus::fromShipments($shipments);
    }
}
