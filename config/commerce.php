<?php

return [

    /*
    | Requests per minute per app key + IP on the store-backed endpoints.
    | `scoped_search` is an extra limit on /v1/catalog/search within a
    | collection, which scans several pages of results per request.
    | `order_status` is an extra limit on /v1/orders/{id}/status, which
    | checks the shopper's phone or email against the order;
    | `order_status_failed_contacts` caps wrong phone/email attempts on one
    | order per hour, from any IP and whichever form of the order id is used.
    */
    'rate_limits' => [
        'catalog' => (int) env('COMMERCE_CATALOG_RATE_LIMIT', 300),
        'orders' => (int) env('COMMERCE_ORDERS_RATE_LIMIT', 60),
        'scoped_search' => (int) env('COMMERCE_SCOPED_SEARCH_RATE_LIMIT', 60),
        'order_status' => (int) env('COMMERCE_ORDER_STATUS_RATE_LIMIT', 10),
        'order_status_failed_contacts' => (int) env('COMMERCE_ORDER_STATUS_FAILED_CONTACTS_PER_HOUR', 20),
    ],

    /*
    | Customer accounts (/v1/customer/*), per client. `customer` is every route
    | per IP a minute; `login` per IP and email a minute; `login_per_email`
    | failed logins (and wrong current passwords) per email an hour from any IP;
    | `signup` per IP a minute; `password_reset` per email and IP an hour and
    | `password_reset_per_email` per email an hour; `password_check` current
    | password checks (password change, account deletion) per customer a minute.
    */
    'customer_rate_limits' => [
        'customer' => (int) env('CUSTOMER_RATE_LIMIT', 120),
        'login' => (int) env('CUSTOMER_LOGIN_RATE_LIMIT', 5),
        'login_per_email' => (int) env('CUSTOMER_LOGIN_PER_EMAIL_PER_HOUR', 20),
        'signup' => (int) env('CUSTOMER_SIGNUP_RATE_LIMIT', 3),
        'password_reset' => (int) env('CUSTOMER_PASSWORD_RESET_PER_HOUR', 3),
        'password_reset_per_email' => (int) env('CUSTOMER_PASSWORD_RESET_PER_EMAIL_PER_HOUR', 10),
        'password_check' => (int) env('CUSTOMER_PASSWORD_CHECK_RATE_LIMIT', 5),
    ],

    /*
    | Shopify metafields read into the neutral product `attributes` (origin,
    | pack_size) and variant `pack_size`. A variant's value overrides the
    | product's. The metafields need Storefront API access in the store admin.
    */
    'shopify' => [
        'metafields' => [
            'origin' => ['namespace' => 'custom', 'key' => 'origin'],
            'pack_size' => ['namespace' => 'custom', 'key' => 'pack_size'],
        ],
        'variant_metafields' => [
            'pack_size' => ['namespace' => 'custom', 'key' => 'pack_size'],
        ],
    ],

    /*
    | Server-to-server secret for POST /v1/orders/{id}/tracking-status (staff
    | testing tool, sent as X-Staff-Secret). Unset turns the endpoint off.
    */
    'tracking_override_secret' => env('TRACKING_OVERRIDE_SECRET'),

    /*
    | Email used for a guest order (the shopper gave none) when the client has no
    | valid contact email in Store details: on the store order and in PSP calls,
    | and sent to the app in /v1/app-config checkout.guest_email. Neither this nor
    | the client's contact email is matched by the order status lookup.
    */
    'checkout' => [
        'guest_email' => env('CHECKOUT_GUEST_EMAIL', 'info@yottocode.com'),
    ],

];
