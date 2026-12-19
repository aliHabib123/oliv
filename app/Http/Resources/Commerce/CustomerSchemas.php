<?php

namespace App\Http\Resources\Commerce;

use OpenApi\Attributes as OA;

/**
 * OpenAPI components for /v1/customer/* (card 2.4). The JSON contract in
 * contracts/customer/v1 is the full spec; these mirror it for the docs.
 */
#[OA\Schema(schema: 'CustomerAddress', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'is_default', type: 'boolean'),
    new OA\Property(property: 'first_name', type: 'string'),
    new OA\Property(property: 'last_name', type: 'string'),
    new OA\Property(property: 'address1', type: 'string'),
    new OA\Property(property: 'address2', type: 'string', nullable: true),
    new OA\Property(property: 'city', type: 'string'),
    new OA\Property(property: 'province', type: 'string', nullable: true, description: 'Area or district, free text'),
    new OA\Property(property: 'province_code', type: 'string', nullable: true, example: 'DU'),
    new OA\Property(property: 'country_code', type: 'string', example: 'AE'),
    new OA\Property(property: 'zip', type: 'string', nullable: true),
    new OA\Property(property: 'phone', type: 'string', nullable: true),
])]
#[OA\Schema(schema: 'CustomerAddressInput', required: ['first_name', 'last_name', 'address1', 'city', 'country_code'], properties: [
    new OA\Property(property: 'first_name', type: 'string', maxLength: 255),
    new OA\Property(property: 'last_name', type: 'string', maxLength: 255),
    new OA\Property(property: 'address1', type: 'string', maxLength: 255),
    new OA\Property(property: 'address2', type: 'string', nullable: true, maxLength: 255),
    new OA\Property(property: 'city', type: 'string', maxLength: 255),
    new OA\Property(property: 'province', type: 'string', nullable: true, maxLength: 255),
    new OA\Property(property: 'province_code', type: 'string', nullable: true, pattern: '^[A-Z0-9]{1,3}$'),
    new OA\Property(property: 'country_code', type: 'string', pattern: '^[A-Z]{2}$'),
    new OA\Property(property: 'zip', type: 'string', nullable: true, maxLength: 20),
    new OA\Property(property: 'phone', type: 'string', nullable: true, maxLength: 32),
    new OA\Property(property: 'is_default', type: 'boolean', description: 'true makes it the default; the first address is always the default'),
])]
#[OA\Schema(schema: 'Customer', properties: [
    new OA\Property(property: 'id', type: 'string'),
    new OA\Property(property: 'email', type: 'string'),
    new OA\Property(property: 'first_name', type: 'string', nullable: true),
    new OA\Property(property: 'last_name', type: 'string', nullable: true),
    new OA\Property(property: 'phone', type: 'string', nullable: true, description: 'E.164'),
    new OA\Property(property: 'accepts_marketing', type: 'boolean'),
    new OA\Property(property: 'default_address', ref: '#/components/schemas/CustomerAddress', nullable: true),
])]
#[OA\Schema(schema: 'CustomerSession', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'token', type: 'string', description: 'Send as X-Customer-Token; renew before expires_at'),
    new OA\Property(property: 'expires_at', type: 'string', format: 'date-time'),
    new OA\Property(property: 'sign_in', type: 'string', enum: ['password', 'store', 'google', 'apple'], description: 'How the shopper signed in; only password sessions can change the email or password'),
    new OA\Property(property: 'created', type: 'boolean', description: 'The account was created by this sign-in (sign-up), e.g. to log sign_up rather than login'),
    new OA\Property(property: 'customer', ref: '#/components/schemas/Customer'),
])]
#[OA\Schema(schema: 'CustomerSignInOptions', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'method', type: 'string', enum: ['store', 'password', 'none']),
    new OA\Property(property: 'store', type: 'object', nullable: true, properties: [
        new OA\Property(property: 'authorization_endpoint', type: 'string', format: 'uri'),
        new OA\Property(property: 'client_id', type: 'string'),
        new OA\Property(property: 'redirect_uri', type: 'string'),
        new OA\Property(property: 'scope', type: 'string'),
    ]),
    new OA\Property(property: 'social', type: 'object', properties: [
        new OA\Property(property: 'google', type: 'object', nullable: true, properties: [
            new OA\Property(property: 'ios_client_id', type: 'string'),
            new OA\Property(property: 'android_client_id', type: 'string'),
            new OA\Property(property: 'web_client_id', type: 'string'),
        ]),
        new OA\Property(property: 'apple', type: 'object', nullable: true, properties: [
            new OA\Property(property: 'services_id', type: 'string'),
            new OA\Property(property: 'redirect_uri', type: 'string', format: 'uri'),
        ]),
    ]),
])]
#[OA\Schema(schema: 'CustomerProfile', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'customer', ref: '#/components/schemas/Customer'),
    new OA\Property(property: 'token', type: 'string', description: 'Only after a password change: the new token (older ones are revoked)'),
    new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', description: 'Only with token'),
])]
#[OA\Schema(schema: 'CustomerAddresses', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CustomerAddress'), description: 'Default first, then newest first; at most 100'),
    new OA\Property(property: 'address_id', type: 'string', description: 'Create and update only: the saved address\'s id'),
])]
#[OA\Schema(schema: 'CustomerOrders', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'number', type: 'string', example: '#1142'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
        new OA\Property(property: 'cancelled_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'payment_status', type: 'string'),
        new OA\Property(property: 'fulfillment_status', type: 'string'),
        new OA\Property(property: 'tracking_status', type: 'string', enum: ['order_placed', 'out_for_delivery', 'delivered']),
        new OA\Property(property: 'total', ref: '#/components/schemas/CommerceMoney'),
        new OA\Property(property: 'subtotal', ref: '#/components/schemas/CommerceMoney', nullable: true),
        new OA\Property(property: 'item_count', type: 'integer'),
    ])),
    new OA\Property(property: 'page', properties: [
        new OA\Property(property: 'has_next_page', type: 'boolean'),
        new OA\Property(property: 'end_cursor', type: 'string', nullable: true),
    ], type: 'object'),
])]
#[OA\Schema(schema: 'CustomerOrder', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'data', type: 'object', description: 'CommerceOrder with saved-address keys (zip, country_code, province_code, province = area) in shipping_address and billing_address; see contracts/customer/v1/order.schema.json'),
])]
#[OA\Schema(schema: 'CustomerWishlist', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'product_ids', type: 'array', items: new OA\Items(type: 'string'), description: 'Newest first, at most 500'),
])]
#[OA\Schema(schema: 'CustomerAck', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: true),
    new OA\Property(property: 'message', type: 'string'),
])]
#[OA\Schema(schema: 'CustomerError', properties: [
    new OA\Property(property: 'ok', type: 'boolean', example: false),
    new OA\Property(property: 'error', type: 'string', description: 'token_missing, token_invalid, invalid_credentials, not_found, validation_failed, wishlist_full, rate_limited, store_unavailable'),
    new OA\Property(property: 'message', type: 'string', description: 'In the Accept-Language language (en/ar)'),
    new OA\Property(property: 'errors', type: 'object', description: 'validation_failed only: field => messages'),
    new OA\Property(property: 'retry_after', type: 'integer', description: 'rate_limited only: seconds (also the Retry-After header)'),
])]
class CustomerSchemas {}
