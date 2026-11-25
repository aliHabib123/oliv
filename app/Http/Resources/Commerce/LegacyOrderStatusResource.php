<?php

namespace App\Http\Resources\Commerce;

use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\OrderLine;
use App\Services\Commerce\Data\Shipment;
use App\Services\Commerce\Data\ShipmentItem;
use App\Services\Commerce\Data\Tracking;

/**
 * The `/v1/orders/{id}/status` shape from before the commerce layer (amounts as
 * decimal strings, Shopify-style address keys). Kept so current app builds keep
 * working; new clients read the neutral `data` key instead.
 */
class LegacyOrderStatusResource
{
    public const ORDER_PLACED = 'order_placed';

    public const OUT_FOR_DELIVERY = 'out_for_delivery';

    public const DELIVERED = 'delivered';

    /**
     * @param  callable(string): string  $encodeId
     */
    public static function make(Order $order, callable $encodeId): array
    {
        $address = $order->shippingAddress;

        return [
            'order_id' => $encodeId($order->id),
            'order_name' => $order->number,
            'created_at' => $order->createdAt,
            'financial_status' => $order->paymentStatus->value,
            'fulfillment_status' => $order->fulfillmentStatus->value,
            'tracking_status' => self::trackingStatus($order),
            'cancelled_at' => $order->cancelledAt,
            'cancel_reason' => $order->cancelReason ? strtoupper($order->cancelReason) : null,
            'total' => [
                'subtotal' => self::amount($order->subtotal),
                'shipping' => self::amount($order->shipping),
                'tax' => self::amount($order->tax),
                'total' => self::amount($order->total),
                'currency' => $order->total?->currency ?? 'AED',
            ],
            'email' => $order->email,
            'phone' => $order->phone,
            'shipping_address' => $address ? [
                'firstName' => $address->firstName,
                'lastName' => $address->lastName,
                'address1' => $address->address1,
                'address2' => $address->address2,
                'city' => $address->city,
                'province' => $address->province,
                'country' => $address->country,
                'zip' => $address->postalCode,
                'phone' => $address->phone,
            ] : null,
            'line_items' => array_map(fn (OrderLine $line) => [
                'title' => $line->title,
                'variant_title' => $line->variantTitle,
                'sku' => $line->sku,
                'quantity' => $line->quantity,
                'total' => self::amount($line->total),
            ], $order->lines),
            'fulfillments' => array_map(fn (Shipment $shipment) => [
                'id' => $encodeId($shipment->id),
                'status' => $shipment->status,
                'created_at' => $shipment->createdAt,
                'updated_at' => $shipment->updatedAt,
                'delivered_at' => $shipment->deliveredAt,
                'estimated_delivery_at' => $shipment->estimatedDeliveryAt,
                'tracking' => array_map(fn (Tracking $tracking) => $tracking->toArray(), $shipment->tracking),
                'items' => array_map(fn (ShipmentItem $item) => $item->toArray(), $shipment->items),
            ], $order->shipments),
        ];
    }

    /**
     * Delivered once any shipment is delivered, out for delivery once any shipment exists.
     */
    public static function trackingStatus(Order $order): string
    {
        return match (true) {
            collect($order->shipments)->contains(fn (Shipment $shipment) => filled($shipment->deliveredAt)) => self::DELIVERED,
            $order->shipments !== [] => self::OUT_FOR_DELIVERY,
            default => self::ORDER_PLACED,
        };
    }

    private static function amount(?Money $money): string
    {
        return $money?->toDecimal() ?? '0';
    }
}
