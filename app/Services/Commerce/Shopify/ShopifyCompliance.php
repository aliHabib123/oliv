<?php

namespace App\Services\Commerce\Shopify;

use App\Services\Privacy\Shopper;

/**
 * Shopify's mandatory compliance webhooks (customers/data_request, customers/redact,
 * shop/redact) in YottoCode's terms. Payloads carry bare numeric ids; YottoCode stores
 * customer and order ids as GIDs, and older cart rows the bare number, so both are matched.
 */
final class ShopifyCompliance
{
    public static function shopper(array $payload): Shopper
    {
        $customer = is_array($payload['customer'] ?? null) ? $payload['customer'] : [];
        $id = self::numericId($customer['id'] ?? null);
        $orders = $payload['orders_to_redact'] ?? $payload['orders_requested'] ?? [];

        return Shopper::fromArray([
            'customer_ids' => $id ? ["gid://shopify/Customer/{$id}", $id] : [],
            'email' => is_string($customer['email'] ?? null) ? $customer['email'] : null,
            'phone' => is_string($customer['phone'] ?? null) ? $customer['phone'] : null,
            'order_ids' => array_values(array_filter(array_map(
                fn (mixed $order) => ($order = self::numericId($order)) ? "gid://shopify/Order/{$order}" : null,
                is_array($orders) ? $orders : [],
            ))),
        ]);
    }

    /**
     * The id Shopify gives a customers/data_request, to quote back to the store.
     */
    public static function requestId(array $payload): ?string
    {
        return self::numericId($payload['data_request']['id'] ?? null);
    }

    private static function numericId(mixed $id): ?string
    {
        return (is_int($id) || (is_string($id) && ctype_digit($id))) && (string) $id !== '0' ? (string) $id : null;
    }
}
