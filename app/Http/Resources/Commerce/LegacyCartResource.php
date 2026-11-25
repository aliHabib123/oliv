<?php

namespace App\Http\Resources\Commerce;

use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLine;
use App\Services\Commerce\Data\Image;
use App\Services\Commerce\Data\Money;

/**
 * The cart shape `/v1/cart*` returned before the commerce layer (Shopify Storefront
 * field names, `lines.edges[].node`). Kept so current app builds keep working; new
 * clients read the neutral `data` key instead. Remove once no build reads `cart`.
 */
class LegacyCartResource
{
    public static function make(?Cart $cart): ?array
    {
        if (! $cart) {
            return null;
        }

        $total = self::money($cart->total);

        return [
            'id' => $cart->id,
            'totalQuantity' => $cart->totalQuantity,
            'lines' => [
                'edges' => array_map(fn (CartLine $line) => ['node' => self::line($line)], $cart->lines),
            ],
            'estimatedCost' => ['totalAmount' => $total],
            'cost' => [
                'subtotalAmount' => self::money($cart->subtotal),
                'totalAmount' => $total,
            ],
        ];
    }

    private static function line(CartLine $line): array
    {
        $variant = $line->variant;

        return [
            'id' => $line->id,
            'quantity' => $line->quantity,
            'merchandise' => [
                'id' => $variant->id,
                'title' => $variant->title,
                'priceV2' => self::money($variant->price),
                'compareAtPriceV2' => self::money($variant->compareAtPrice),
                'availableForSale' => $variant->available,
                'quantityAvailable' => $variant->quantityAvailable,
                'selectedOptions' => array_map(
                    fn (string $name, string $value) => ['name' => $name, 'value' => $value],
                    array_keys($variant->options),
                    array_values($variant->options),
                ),
                'image' => self::image($variant->image),
                'product' => [
                    'id' => $line->productId,
                    'title' => $line->productTitle,
                    'description' => '',
                    'featuredImage' => self::image($line->productImage),
                ],
            ],
        ];
    }

    private static function money(?Money $money): ?array
    {
        return $money ? ['amount' => $money->toDecimal(), 'currencyCode' => $money->currency] : null;
    }

    private static function image(?Image $image): ?array
    {
        return $image ? ['url' => $image->url, 'altText' => $image->alt] : null;
    }
}
