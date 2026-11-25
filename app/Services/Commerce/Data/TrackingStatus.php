<?php

namespace App\Services\Commerce\Data;

/**
 * The shopper-facing timeline step: delivered once any shipment is delivered,
 * out for delivery once any shipment exists, otherwise placed.
 */
enum TrackingStatus: string
{
    case OrderPlaced = 'order_placed';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';

    /**
     * @param  list<Shipment>  $shipments
     */
    public static function fromShipments(array $shipments): self
    {
        return match (true) {
            collect($shipments)->contains(fn (Shipment $shipment) => filled($shipment->deliveredAt)) => self::Delivered,
            $shipments !== [] => self::OutForDelivery,
            default => self::OrderPlaced,
        };
    }
}
