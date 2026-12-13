<?php

namespace App\Http\Resources\Commerce;

use OpenApi\Attributes as OA;

/**
 * OpenAPI components for the platform-neutral commerce payloads. All ids are
 * opaque strings; money is minor units plus an ISO 4217 code.
 */
#[OA\Schema(schema: 'CommerceMoney', properties: [
    new OA\Property(property: 'amount', type: 'integer', description: 'Minor units, e.g. 1250 = 12.50 AED, 1250 = 1.250 KWD', example: 14900),
    new OA\Property(property: 'currency', type: 'string', example: 'AED'),
])]
#[OA\Schema(schema: 'CommerceImage', properties: [
    new OA\Property(property: 'url', type: 'string'),
    new OA\Property(property: 'alt', type: 'string', nullable: true),
    new OA\Property(property: 'width', type: 'integer', nullable: true),
    new OA\Property(property: 'height', type: 'integer', nullable: true),
])]
#[OA\Schema(schema: 'CommerceVariant', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'title', type: 'string'),
    new OA\Property(property: 'price', ref: '#/components/schemas/CommerceMoney'),
    new OA\Property(property: 'available', type: 'boolean'),
    new OA\Property(property: 'compare_at_price', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'sku', type: 'string', nullable: true),
    new OA\Property(property: 'options', type: 'object', description: 'Option name => value; always an object, {} when empty', example: ['Size' => 'M']),
    new OA\Property(property: 'image', ref: '#/components/schemas/CommerceImage', nullable: true),
    new OA\Property(property: 'quantity_available', type: 'integer', nullable: true, description: 'Null when the store does not expose stock levels'),
    new OA\Property(property: 'pack_size', type: 'string', nullable: true, description: 'Display string, e.g. "500 g": the variant\'s own pack size, else the product\'s attributes.pack_size. Null in carts.', example: '500 g'),
])]
#[OA\Schema(schema: 'CommerceProduct', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'title', type: 'string'),
    new OA\Property(property: 'slug', type: 'string', nullable: true),
    new OA\Property(property: 'description', type: 'string'),
    new OA\Property(property: 'description_html', type: 'string', nullable: true),
    new OA\Property(property: 'brand', type: 'string', nullable: true),
    new OA\Property(property: 'product_type', type: 'string', nullable: true),
    new OA\Property(property: 'tags', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'available', type: 'boolean'),
    new OA\Property(property: 'min_price', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'max_price', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'compare_at_price', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'featured_image', ref: '#/components/schemas/CommerceImage', nullable: true),
    new OA\Property(property: 'images', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceImage')),
    new OA\Property(property: 'options', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'values', type: 'array', items: new OA\Items(type: 'string')),
    ])),
    new OA\Property(property: 'variants', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceVariant')),
    new OA\Property(property: 'collection_ids', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'attributes', type: 'object', description: 'Extra store fields as strings. `origin` and `pack_size` are set when the store has them; other keys (e.g. material) are store-specific. Always an object, {} when empty.', properties: [
        new OA\Property(property: 'origin', type: 'string', description: 'Country or region of origin', example: 'Oman'),
        new OA\Property(property: 'pack_size', type: 'string', description: 'Display string, e.g. "1 kg", "250 ml", "12 pieces"', example: '1 kg'),
    ], additionalProperties: new OA\AdditionalProperties(type: 'string')),
    new OA\Property(property: 'brand_id', type: 'string', nullable: true, description: 'Pass as brand[] to filter products; same as a brand\'s id'),
    new OA\Property(property: 'url', type: 'string', nullable: true, description: 'The product\'s web page, for sharing'),
])]
#[OA\Schema(schema: 'CommercePageInfo', properties: [
    new OA\Property(property: 'has_next_page', type: 'boolean'),
    new OA\Property(property: 'end_cursor', type: 'string', nullable: true, description: 'Opaque; send as `after` for the next page'),
])]
#[OA\Schema(schema: 'CommerceFacet', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'label', type: 'string'),
    new OA\Property(property: 'type', type: 'string', enum: ['list', 'price_range', 'boolean']),
    new OA\Property(property: 'values', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'label', type: 'string'),
        new OA\Property(property: 'token', type: 'string', description: 'Opaque; send as facet[] to apply'),
        new OA\Property(property: 'count', type: 'integer'),
    ])),
])]
#[OA\Schema(schema: 'CommerceProductPage', properties: [
    new OA\Property(property: 'ok', type: 'boolean'),
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceProduct')),
    new OA\Property(property: 'page', ref: '#/components/schemas/CommercePageInfo'),
    new OA\Property(property: 'facets', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceFacet')),
    new OA\Property(property: 'total_count', type: 'integer', nullable: true),
])]
#[OA\Schema(schema: 'CommerceCollection', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'title', type: 'string'),
    new OA\Property(property: 'slug', type: 'string', nullable: true),
    new OA\Property(property: 'description', type: 'string'),
    new OA\Property(property: 'image', ref: '#/components/schemas/CommerceImage', nullable: true),
])]
#[OA\Schema(schema: 'CommerceCategory', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'title', type: 'string'),
    new OA\Property(property: 'collection_id', type: 'string', nullable: true, description: 'Set when type is collection; pass to /v1/catalog/products to list the category'),
    new OA\Property(property: 'slug', type: 'string', nullable: true, description: 'Handle of the linked collection, product or page (a product slug works with /v1/catalog/product?slug=)'),
    new OA\Property(property: 'image', ref: '#/components/schemas/CommerceImage', nullable: true),
    new OA\Property(property: 'children', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceCategory')),
    new OA\Property(property: 'type', type: 'string', enum: ['collection', 'url', 'page', 'product', 'other']),
    new OA\Property(property: 'url', type: 'string', nullable: true, description: 'Web address of the menu item'),
])]
#[OA\Schema(schema: 'CommerceBrand', properties: [
    new OA\Property(property: 'id', type: 'string', description: 'Pass as brand[] to filter products'),
    new OA\Property(property: 'name', type: 'string'),
    new OA\Property(property: 'logo', ref: '#/components/schemas/CommerceImage', nullable: true),
])]
#[OA\Schema(schema: 'CommerceCart', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'lines', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'quantity', type: 'integer'),
        new OA\Property(property: 'variant', ref: '#/components/schemas/CommerceVariant'),
        new OA\Property(property: 'product_id', type: 'string'),
        new OA\Property(property: 'product_title', type: 'string'),
        new OA\Property(property: 'product_slug', type: 'string', nullable: true),
        new OA\Property(property: 'total', ref: '#/components/schemas/CommerceMoney', nullable: true),
        new OA\Property(property: 'product_image', ref: '#/components/schemas/CommerceImage', nullable: true),
    ])),
    new OA\Property(property: 'total_quantity', type: 'integer'),
    new OA\Property(property: 'subtotal', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'total', ref: '#/components/schemas/CommerceMoney', nullable: true),
])]
#[OA\Schema(schema: 'CommerceOrder', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'number', type: 'string', nullable: true, example: '#1142'),
    new OA\Property(property: 'total', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'subtotal', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'shipping', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'tax', ref: '#/components/schemas/CommerceMoney', nullable: true),
    new OA\Property(property: 'payment_status', type: 'string', enum: ['pending', 'authorized', 'paid', 'partially_paid', 'partially_refunded', 'refunded', 'voided', 'expired', 'unknown']),
    new OA\Property(property: 'fulfillment_status', type: 'string', enum: ['unfulfilled', 'scheduled', 'on_hold', 'in_progress', 'partially_fulfilled', 'fulfilled', 'restocked', 'unknown']),
    new OA\Property(property: 'tracking_status', type: 'string', enum: ['order_placed', 'out_for_delivery', 'delivered']),
    new OA\Property(property: 'discount', ref: '#/components/schemas/CommerceMoney', nullable: true, description: 'Total discounts, a positive amount'),
    new OA\Property(property: 'payment_method', type: 'string', nullable: true, description: 'Display name, e.g. "Cash on Delivery"'),
    new OA\Property(property: 'email', type: 'string', nullable: true),
    new OA\Property(property: 'phone', type: 'string', nullable: true),
    new OA\Property(property: 'created_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'cancelled_at', type: 'string', format: 'date-time', nullable: true),
    new OA\Property(property: 'cancel_reason', type: 'string', nullable: true),
    new OA\Property(property: 'shipping_address', type: 'object', nullable: true, description: 'first_name, last_name, address1, address2, city, province, country, postal_code, phone, province_code, country_code, area'),
    new OA\Property(property: 'billing_address', type: 'object', nullable: true, description: 'Same keys as shipping_address'),
    new OA\Property(property: 'lines', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'quantity', type: 'integer'),
        new OA\Property(property: 'total', ref: '#/components/schemas/CommerceMoney', nullable: true, description: 'After discounts'),
        new OA\Property(property: 'variant_title', type: 'string', nullable: true),
        new OA\Property(property: 'sku', type: 'string', nullable: true),
        new OA\Property(property: 'variant_id', type: 'string', nullable: true),
        new OA\Property(property: 'product_id', type: 'string', nullable: true),
        new OA\Property(property: 'image', ref: '#/components/schemas/CommerceImage', nullable: true),
        new OA\Property(property: 'options', type: 'object', description: 'Option name => value; {} when none', example: ['Size' => 'M']),
        new OA\Property(property: 'unit_price', ref: '#/components/schemas/CommerceMoney', nullable: true, description: 'One unit, before discounts'),
    ])),
    new OA\Property(property: 'shipments', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'status', type: 'string'),
        new OA\Property(property: 'tracking', type: 'array', items: new OA\Items(properties: [
            new OA\Property(property: 'company', type: 'string', nullable: true),
            new OA\Property(property: 'number', type: 'string', nullable: true),
            new OA\Property(property: 'url', type: 'string', nullable: true),
        ])),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(properties: [
            new OA\Property(property: 'title', type: 'string'),
            new OA\Property(property: 'quantity', type: 'integer'),
        ])),
        new OA\Property(property: 'created_at', type: 'string', nullable: true),
        new OA\Property(property: 'updated_at', type: 'string', nullable: true),
        new OA\Property(property: 'delivered_at', type: 'string', nullable: true),
        new OA\Property(property: 'estimated_delivery_at', type: 'string', nullable: true),
    ])),
])]
class CommerceSchemas {}
