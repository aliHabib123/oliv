<?php

namespace App\Http\Resources\Commerce;

use App\Services\Commerce\Data\Address;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAddress;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\OrderLine;
use App\Services\Commerce\Data\Shipment;
use App\Services\Commerce\Data\Tracking;
use App\Services\Commerce\IdCodec;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The customer/v1 payloads (contracts/customer/v1). Orders differ from the 2.1 Order DTO
 * in their address keys (zip, country_code, province_code, province as the free-text area),
 * UTC dates with a trailing Z and contract-safe status strings. Every id goes through IdCodec.
 */
class CustomerPayload
{
    public function __construct(
        private IdCodec $ids,
        private string $platform,
    ) {}

    public function customer(Customer $customer): array
    {
        return $this->ids->encodeArray($this->platform, $customer->toArray());
    }

    /**
     * @param  list<CustomerAddress>  $addresses
     */
    public function addresses(array $addresses): array
    {
        return $this->ids->encodeArray($this->platform, array_map(fn (CustomerAddress $address) => $address->toArray(), $addresses));
    }

    public function order(Order $order): array
    {
        $currency = $order->total?->currency ?? 'USD';

        return $this->ids->encodeArray($this->platform, [
            'id' => $order->id,
            'number' => $order->number ?: $order->id,
            'created_at' => self::utc($order->createdAt) ?? self::utc('now'),
            'cancelled_at' => self::utc($order->cancelledAt),
            'cancel_reason' => self::code($order->cancelReason),
            'payment_status' => $order->paymentStatus->value,
            'fulfillment_status' => $order->fulfillmentStatus->value,
            'tracking_status' => $order->trackingStatus->value,
            'total' => ($order->total ?? new Money(0, $currency))->toArray(),
            'subtotal' => $order->subtotal?->toArray(),
            'shipping' => $order->shipping?->toArray(),
            'tax' => $order->tax?->toArray(),
            'discount' => $order->discount?->toArray(),
            'payment_method' => $order->paymentMethod,
            'email' => $order->email,
            'phone' => $order->phone,
            'shipping_address' => self::address($order->shippingAddress),
            'billing_address' => self::address($order->billingAddress),
            'lines' => array_map(fn (OrderLine $line) => [
                'title' => $line->title,
                'variant_title' => $line->variantTitle,
                'quantity' => max(0, $line->quantity),
                'sku' => $line->sku,
                'product_id' => $line->productId,
                'variant_id' => $line->variantId,
                'image' => $line->image && str_starts_with($line->image->url, 'https://') ? $line->image->toArray() : null,
                'options' => (object) $line->options,
                'unit_price' => $line->unitPrice?->toArray(),
                'total' => $line->total?->toArray(),
            ], $order->lines),
            'shipments' => array_map(fn (Shipment $shipment) => [
                'id' => $shipment->id,
                'status' => self::code($shipment->status) ?? 'unknown',
                'tracking' => array_map(fn (Tracking $tracking) => [
                    'company' => $tracking->company,
                    'number' => $tracking->number,
                    'url' => is_string($tracking->url) && preg_match('~^https?://~', $tracking->url) ? $tracking->url : null,
                ], $shipment->tracking),
                'items' => array_map(fn ($item) => ['title' => $item->title, 'quantity' => max(0, $item->quantity)], $shipment->items),
                'created_at' => self::utc($shipment->createdAt),
                'updated_at' => self::utc($shipment->updatedAt),
                'delivered_at' => self::utc($shipment->deliveredAt),
                'estimated_delivery_at' => self::utc($shipment->estimatedDeliveryAt),
            ], $order->shipments),
        ]);
    }

    public function orderSummary(Order $order): array
    {
        $full = $this->order($order);

        return [
            ...array_intersect_key($full, array_flip(['id', 'number', 'created_at', 'cancelled_at', 'payment_status', 'fulfillment_status', 'tracking_status', 'total', 'subtotal'])),
            'item_count' => array_sum(array_map(fn (OrderLine $line) => max(0, $line->quantity), $order->lines)),
        ];
    }

    private static function address(?Address $address): ?array
    {
        if (! $address) {
            return null;
        }

        $country = strtoupper((string) $address->countryCode);
        $province = strtoupper((string) $address->provinceCode);

        return [
            'first_name' => $address->firstName,
            'last_name' => $address->lastName,
            'address1' => $address->address1,
            'address2' => $address->address2,
            'city' => $address->city,
            'province' => $address->area,
            'province_code' => preg_match('/^[A-Z0-9]{1,3}$/', $province) ? $province : null,
            'country_code' => preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
            'zip' => $address->postalCode,
            'phone' => $address->phone,
        ];
    }

    private static function utc(?string $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($date)->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A lower-case code (`^[a-z][a-z0-9_]*$`), or null.
     */
    private static function code(?string $value): ?string
    {
        $code = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $value)), '_');

        return preg_match('/^[a-z][a-z0-9_]*$/', $code) ? $code : null;
    }
}
