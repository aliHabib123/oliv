<?php

namespace App\Services\Shopify;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Support\StoreTimeout;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ShopifyAdminService
{
    private const API_VERSION = '2025-10';

    public function __construct(
        private ShopifyAdminTokenService $tokenService
    ) {}

    /**
     * Create a Shopify order from a checkout session.
     *
     * @return array{order_id: string, order_name: string, order_data: array}
     *
     * @throws \RuntimeException
     */
    public function createOrder(CheckoutSession $session): array
    {
        $tenant = $session->tenant;

        $lineItems = collect($session->line_items)->map(fn (array $item) => [
            'variantId' => $item['variant_id'],
            'quantity' => $item['quantity'],
        ])->all();

        $shippingAddress = $this->buildShopifyAddress($session->shipping_address);

        $mutation = <<<'GRAPHQL'
            mutation orderCreate($order: OrderCreateOrderInput!, $options: OrderCreateOptionsInput) {
                orderCreate(order: $order, options: $options) {
                    order {
                        id
                        name
                        totalPriceSet {
                            shopMoney { amount currencyCode }
                        }
                    }
                    userErrors { field message }
                }
            }
        GRAPHQL;

        // Format phone for Shopify (E.164 format required)
        $phone = $this->formatPhoneForShopify($session->customer_phone);

        $orderInput = [
            'lineItems' => $lineItems,
            'shippingAddress' => $shippingAddress,
            'email' => $session->customer_email,
            'currency' => $session->currency,
            'note' => "Native checkout session: {$session->session_uuid}",
            // Lets a future lookup-before-create find an order whose response was lost.
            'sourceIdentifier' => $session->session_uuid,
        ];

        // Only include phone if valid
        if ($phone) {
            $orderInput['phone'] = $phone;
        }

        // A signed-in shopper's order shows in their order history.
        if ($session->customer_id) {
            $orderInput['customer'] = ['toAssociate' => ['id' => $session->customer_id]];
        }

        $variables = [
            'order' => $orderInput,
            'options' => [
                'inventoryBehaviour' => 'DECREMENT_OBEYING_POLICY',
            ],
        ];

        Log::info('Shopify orderCreate request', [
            'session_uuid' => $session->session_uuid,
            'tenant_id' => $tenant->id,
            'line_items_count' => count($lineItems),
            'currency' => $session->currency,
        ]);

        $data = $this->adminGraphql($tenant, $mutation, $variables);

        // Ids only: no shopper details in logs (card 3.14).
        Log::info('Shopify orderCreate response', [
            'session_uuid' => $session->session_uuid,
            'order_id' => $data['orderCreate']['order']['id'] ?? null,
            'order_name' => $data['orderCreate']['order']['name'] ?? null,
        ]);

        $errors = $data['orderCreate']['userErrors'] ?? [];
        if (! empty($errors)) {
            $errorMsg = collect($errors)->pluck('message')->implode(', ');
            Log::error('Shopify orderCreate userErrors', [
                'session_uuid' => $session->session_uuid,
                'errors' => $errors,
            ]);
            throw new \RuntimeException("Shopify orderCreate failed: {$errorMsg}");
        }

        $order = $data['orderCreate']['order'] ?? null;
        if (! $order || empty($order['id'])) {
            throw new \RuntimeException('Shopify orderCreate returned no order');
        }

        return [
            'order_id' => $order['id'],
            'order_name' => $order['name'] ?? '',
            'order_data' => $order,
        ];
    }

    /**
     * Mark a Shopify order as paid.
     *
     * @throws \RuntimeException
     */
    public function markOrderAsPaid(string $shopifyOrderId, PaymentTransaction $transaction): array
    {
        $tenant = $transaction->tenant;

        $mutation = <<<'GRAPHQL'
            mutation orderMarkAsPaid($input: OrderMarkAsPaidInput!) {
                orderMarkAsPaid(input: $input) {
                    order { id }
                    userErrors { field message }
                }
            }
        GRAPHQL;

        $variables = [
            'input' => [
                'id' => $shopifyOrderId,
            ],
        ];

        $data = $this->adminGraphql($tenant, $mutation, $variables);

        $errors = $data['orderMarkAsPaid']['userErrors'] ?? [];
        if (! empty($errors)) {
            $errorMsg = collect($errors)->pluck('message')->implode(', ');
            Log::error('Shopify orderMarkAsPaid userErrors', [
                'order_id' => $shopifyOrderId,
                'errors' => $errors,
            ]);
            throw new \RuntimeException("Shopify orderMarkAsPaid failed: {$errorMsg}");
        }

        return $data['orderMarkAsPaid']['order'] ?? [];
    }

    /**
     * Get order status including fulfillment, financial, and tracking info.
     *
     * @return array{
     *   order_id: string,
     *   order_name: string,
     *   created_at: string,
     *   financial_status: string,
     *   fulfillment_status: string,
     *   tracking_status: string,
     *   fulfillments: array,
     *   total: array,
     *   email: ?string,
     *   phone: ?string
     * }
     */
    public function getOrderStatus(Tenant $tenant, string $shopifyOrderId): array
    {
        $query = <<<'GRAPHQL'
            query getOrder($id: ID!) {
                order(id: $id) {
                    id
                    name
                    createdAt
                    displayFinancialStatus
                    displayFulfillmentStatus
                    cancelledAt
                    cancelReason
                    totalPriceSet {
                        shopMoney { amount currencyCode }
                    }
                    subtotalPriceSet {
                        shopMoney { amount currencyCode }
                    }
                    totalShippingPriceSet {
                        shopMoney { amount currencyCode }
                    }
                    totalTaxSet {
                        shopMoney { amount currencyCode }
                    }
                    totalDiscountsSet {
                        shopMoney { amount currencyCode }
                    }
                    paymentGatewayNames
                    customer { id }
                    email
                    phone
                    shippingAddress {
                        ...OrderAddress
                    }
                    billingAddress {
                        ...OrderAddress
                    }
                    fulfillments {
                        id
                        status
                        createdAt
                        updatedAt
                        deliveredAt
                        estimatedDeliveryAt
                        trackingInfo {
                            company
                            number
                            url
                        }
                        fulfillmentLineItems(first: 50) {
                            edges {
                                node {
                                    lineItem {
                                        title
                                        quantity
                                    }
                                    quantity
                                }
                            }
                        }
                    }
                    lineItems(first: 50) {
                        edges {
                            node {
                                title
                                variantTitle
                                sku
                                quantity
                                originalTotalSet {
                                    shopMoney { amount currencyCode }
                                }
                                discountedTotalSet {
                                    shopMoney { amount currencyCode }
                                }
                                originalUnitPriceSet {
                                    shopMoney { amount currencyCode }
                                }
                                product { id }
                                variant {
                                    id
                                    selectedOptions { name value }
                                }
                                image { url altText width height }
                            }
                        }
                    }
                }
            }

            fragment OrderAddress on MailingAddress {
                firstName
                lastName
                address1
                address2
                city
                company
                province
                provinceCode
                country
                countryCodeV2
                zip
                phone
            }
        GRAPHQL;

        $data = $this->adminGraphql($tenant, $query, ['id' => $shopifyOrderId]);

        $order = $data['order'] ?? null;
        if (! $order) {
            throw new NotFoundException('Order not found: '.$shopifyOrderId);
        }

        $fulfillments = collect($order['fulfillments'] ?? [])->map(fn ($f) => [
            'id' => $f['id'],
            'status' => strtolower($f['status']),
            'created_at' => $f['createdAt'],
            'updated_at' => $f['updatedAt'],
            'delivered_at' => $f['deliveredAt'],
            'estimated_delivery_at' => $f['estimatedDeliveryAt'],
            'tracking' => $f['trackingInfo'] ?? [],
            'items' => collect($f['fulfillmentLineItems']['edges'] ?? [])->map(fn ($edge) => [
                'title' => $edge['node']['lineItem']['title'],
                'quantity' => $edge['node']['quantity'],
            ])->all(),
        ])->all();

        $trackingStatus = 'order_placed';
        if (collect($fulfillments)->contains(fn ($f) => ! empty($f['delivered_at']))) {
            $trackingStatus = 'delivered';
        } elseif (! empty($fulfillments)) {
            $trackingStatus = 'out_for_delivery';
        }

        return [
            'order_id' => $order['id'],
            'order_name' => $order['name'],
            'created_at' => $order['createdAt'],
            'financial_status' => strtolower($order['displayFinancialStatus'] ?? 'unknown'),
            'fulfillment_status' => strtolower($order['displayFulfillmentStatus'] ?? 'unfulfilled'),
            'tracking_status' => $trackingStatus,
            'cancelled_at' => $order['cancelledAt'],
            'cancel_reason' => $order['cancelReason'],
            'total' => [
                'subtotal' => $order['subtotalPriceSet']['shopMoney']['amount'] ?? '0',
                'shipping' => $order['totalShippingPriceSet']['shopMoney']['amount'] ?? '0',
                'tax' => $order['totalTaxSet']['shopMoney']['amount'] ?? '0',
                'total' => $order['totalPriceSet']['shopMoney']['amount'] ?? '0',
                'discount' => $order['totalDiscountsSet']['shopMoney']['amount'] ?? null,
                'currency' => $order['totalPriceSet']['shopMoney']['currencyCode'] ?? 'AED',
            ],
            'payment_gateways' => $order['paymentGatewayNames'] ?? [],
            'customer_id' => $order['customer']['id'] ?? null,
            'email' => $order['email'] ?? null,
            'phone' => $order['phone'] ?? null,
            'shipping_address' => $order['shippingAddress'] ?? null,
            'billing_address' => $order['billingAddress'] ?? null,
            'line_items' => collect($order['lineItems']['edges'] ?? [])->map(fn ($edge) => [
                'title' => $edge['node']['title'],
                'variant_title' => $edge['node']['variantTitle'] ?? null,
                'sku' => $edge['node']['sku'] ?? null,
                'quantity' => $edge['node']['quantity'],
                'total' => $edge['node']['discountedTotalSet']['shopMoney']['amount'] ?? $edge['node']['originalTotalSet']['shopMoney']['amount'] ?? '0',
                'unit_price' => $edge['node']['originalUnitPriceSet']['shopMoney']['amount'] ?? null,
                'product_id' => $edge['node']['product']['id'] ?? null,
                'variant_id' => $edge['node']['variant']['id'] ?? null,
                'options' => $edge['node']['variant']['selectedOptions'] ?? [],
                'image' => $edge['node']['image'] ?? null,
            ])->all(),
            'fulfillments' => $fulfillments,
        ];
    }

    /**
     * Ids of the given orders that have at least one delivered fulfillment.
     *
     * @param  list<string>  $orderIds
     * @return list<string>
     */
    public function deliveredOrderIds(Tenant $tenant, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $query = <<<'GRAPHQL'
            query orderDeliveries($ids: [ID!]!) {
                nodes(ids: $ids) {
                    ... on Order {
                        id
                        fulfillments(first: 20) { deliveredAt }
                    }
                }
            }
        GRAPHQL;

        $data = $this->adminGraphql($tenant, $query, ['ids' => array_values($orderIds)]);

        return collect($data['nodes'] ?? [])
            ->filter(fn ($node) => is_array($node) && collect($node['fulfillments'] ?? [])->contains(fn ($f) => ! empty($f['deliveredAt'])))
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * File a customer data erasure request (Shopify carries it out after its waiting period).
     *
     * @throws \RuntimeException
     */
    public function requestCustomerDataErasure(Tenant $tenant, string $customerId): void
    {
        $mutation = <<<'GRAPHQL'
            mutation customerRequestDataErasure($customerId: ID!) {
                customerRequestDataErasure(customerId: $customerId) {
                    customerId
                    userErrors { field message code }
                }
            }
        GRAPHQL;

        $data = $this->adminGraphql($tenant, $mutation, ['customerId' => $customerId]);

        // Already gone is what was asked for.
        $errors = collect($data['customerRequestDataErasure']['userErrors'] ?? [])
            ->reject(fn ($error) => ($error['code'] ?? null) === 'DOES_NOT_EXIST');

        if ($errors->isNotEmpty()) {
            throw new \RuntimeException('Shopify customerRequestDataErasure failed: '.$errors->pluck('message')->implode(', '));
        }
    }

    /**
     * Card 8.12: the shop's id and its customer accounts version (CLASSIC or NEW_CUSTOMER_ACCOUNTS).
     *
     * @return array{id: ?string, version: ?string}
     *
     * @throws \RuntimeException
     */
    public function customerAccountsVersion(Tenant $tenant): array
    {
        $query = <<<'GRAPHQL'
            query shopCustomerAccounts {
                shop {
                    id
                    customerAccountsV2 { customerAccountsVersion }
                }
            }
        GRAPHQL;

        $shop = $this->adminGraphql($tenant, $query)['shop'] ?? [];

        return [
            'id' => is_string($shop['id'] ?? null) ? $shop['id'] : null,
            'version' => is_string($shop['customerAccountsV2']['customerAccountsVersion'] ?? null) ? $shop['customerAccountsV2']['customerAccountsVersion'] : null,
        ];
    }

    /**
     * Customer nodes matching a Shopify customer search string, most recently updated first.
     * Needs the `read_customers` scope.
     *
     * @return list<array<string, mixed>>
     */
    public function searchCustomers(Tenant $tenant, string $query, int $first = 20): array
    {
        $graphql = <<<'GRAPHQL'
            query searchCustomers($query: String!, $first: Int!) {
                customers(first: $first, query: $query, sortKey: UPDATED_AT, reverse: true) {
                    nodes {
                        id
                        firstName
                        lastName
                        defaultEmailAddress { emailAddress }
                        defaultPhoneNumber { phoneNumber }
                    }
                }
            }
        GRAPHQL;

        $data = $this->adminGraphql($tenant, $graphql, ['query' => $query, 'first' => $first]);

        return array_values(array_filter($data['customers']['nodes'] ?? [], 'is_array'));
    }

    /**
     * Make the app's subscriptions match `$uris` (topic => callback URL), idempotently: one already
     * at the URL is kept, one for the topic at another URL is moved to it, otherwise one is created.
     * Lists only this app's subscriptions, so other apps on the shop are untouched.
     *
     * @param  array<string, string>  $uris  e.g. ['ORDERS_CREATE' => 'https://…/api/webhooks/shopify/orders/create']
     * @return array<string, string> topic => 'kept' | 'updated' | 'created'
     *
     * @throws \RuntimeException
     */
    public function syncWebhookSubscriptions(Tenant $tenant, array $uris): array
    {
        $query = <<<'GRAPHQL'
            query webhookSubscriptions($topics: [WebhookSubscriptionTopic!]) {
                webhookSubscriptions(first: 100, topics: $topics) {
                    nodes { id topic uri }
                }
            }
        GRAPHQL;

        $existing = collect($this->adminGraphql($tenant, $query, ['topics' => array_keys($uris)])['webhookSubscriptions']['nodes'] ?? [])
            ->groupBy('topic');

        $result = [];

        foreach ($uris as $topic => $uri) {
            $subscriptions = $existing->get($topic, collect());
            $input = ['uri' => $uri, 'format' => 'JSON'];

            if ($subscriptions->contains('uri', $uri)) {
                $result[$topic] = 'kept';
            } elseif ($subscriptions->isNotEmpty()) {
                $this->webhookMutation($tenant, 'webhookSubscriptionUpdate', <<<'GRAPHQL'
                    mutation webhookSubscriptionUpdate($id: ID!, $webhookSubscription: WebhookSubscriptionInput!) {
                        webhookSubscriptionUpdate(id: $id, webhookSubscription: $webhookSubscription) {
                            webhookSubscription { id }
                            userErrors { field message }
                        }
                    }
                GRAPHQL, ['id' => $subscriptions->first()['id'], 'webhookSubscription' => $input]);
                $result[$topic] = 'updated';
            } else {
                $this->webhookMutation($tenant, 'webhookSubscriptionCreate', <<<'GRAPHQL'
                    mutation webhookSubscriptionCreate($topic: WebhookSubscriptionTopic!, $webhookSubscription: WebhookSubscriptionInput!) {
                        webhookSubscriptionCreate(topic: $topic, webhookSubscription: $webhookSubscription) {
                            webhookSubscription { id }
                            userErrors { field message }
                        }
                    }
                GRAPHQL, ['topic' => $topic, 'webhookSubscription' => $input]);
                $result[$topic] = 'created';
            }
        }

        return $result;
    }

    /**
     * Card 6.6: delete the app's subscriptions for these topics. Lists only this app's
     * subscriptions, so other apps on the shop are untouched. A subscription already gone counts
     * as deleted.
     *
     * @param  list<string>  $topics  e.g. ['ORDERS_CREATE']
     * @return list<string> the topics that had a subscription
     *
     * @throws \RuntimeException
     */
    public function deleteWebhookSubscriptions(Tenant $tenant, array $topics): array
    {
        $query = <<<'GRAPHQL'
            query webhookSubscriptions($topics: [WebhookSubscriptionTopic!]) {
                webhookSubscriptions(first: 100, topics: $topics) {
                    nodes { id topic uri }
                }
            }
        GRAPHQL;

        $existing = collect($this->adminGraphql($tenant, $query, ['topics' => $topics])['webhookSubscriptions']['nodes'] ?? [])
            ->filter(fn ($node) => is_array($node) && in_array($node['topic'] ?? null, $topics, true));

        foreach ($existing as $subscription) {
            $this->webhookMutation($tenant, 'webhookSubscriptionDelete', <<<'GRAPHQL'
                mutation webhookSubscriptionDelete($id: ID!) {
                    webhookSubscriptionDelete(id: $id) {
                        deletedWebhookSubscriptionId
                        userErrors { field message }
                    }
                }
            GRAPHQL, ['id' => $subscription['id']]);
        }

        return $existing->pluck('topic')->unique()->values()->all();
    }

    private function webhookMutation(Tenant $tenant, string $root, string $mutation, array $variables): void
    {
        $payload = $this->adminGraphql($tenant, $mutation, $variables)[$root] ?? null;

        // Shopify answers a concurrent duplicate with "Address for this topic has already been taken",
        // and a subscription deleted meanwhile with "Webhook subscription does not exist".
        $errors = collect($payload['userErrors'] ?? [])
            ->reject(fn ($error) => str_contains(strtolower((string) ($error['message'] ?? '')), 'already been taken')
                || ($root === 'webhookSubscriptionDelete' && str_contains(strtolower((string) ($error['message'] ?? '')), 'does not exist')));

        if (! is_array($payload) || $errors->isNotEmpty()) {
            throw new \RuntimeException("Shopify {$root} failed: ".($errors->pluck('message')->implode(', ') ?: 'no result'));
        }
    }

    /**
     * Find order ID by order name (e.g., "#1142" or "1142").
     */
    public function findOrderIdByName(Tenant $tenant, string $orderName): ?string
    {
        // Ensure the name has # prefix for query
        $orderName = ltrim($orderName, '#');

        $query = <<<'GRAPHQL'
            query findOrder($query: String!) {
                orders(first: 1, query: $query) {
                    edges {
                        node {
                            id
                            name
                        }
                    }
                }
            }
        GRAPHQL;

        // Quoted and escaped so the name can't add search terms.
        $data = $this->adminGraphql($tenant, $query, ['query' => 'name:"#'.addcslashes($orderName, '"\\').'"']);

        $edges = $data['orders']['edges'] ?? [];
        if (empty($edges)) {
            return null;
        }

        return $edges[0]['node']['id'] ?? null;
    }

    /**
     * Card 8.12: run an Admin API document kept in the commerce layer (AdminCustomerQueries).
     *
     * @throws \RuntimeException
     */
    public function graphql(Tenant $tenant, string $query, array $variables = []): array
    {
        return $this->adminGraphql($tenant, $query, $variables);
    }

    /**
     * Execute a GraphQL mutation against the Shopify Admin API.
     */
    protected function adminGraphql(Tenant $tenant, string $query, array $variables = []): array
    {
        $domain = $tenant->shopify_shop_domain;

        if (! $domain) {
            throw new \RuntimeException('Missing Shopify shop domain for tenant '.$tenant->id);
        }

        // Get valid token (auto-refreshes if needed)
        $token = $this->tokenService->getValidToken($tenant);

        if (! $token) {
            Log::error('Shopify Admin API: no valid token available', [
                'tenant_id' => $tenant->id,
            ]);
            throw new ShopifyAuthException('Unable to get valid Shopify Admin API token for tenant '.$tenant->id);
        }

        $endpoint = sprintf('https://%s/admin/api/%s/graphql.json', $domain, self::API_VERSION);

        Log::info('Shopify Admin API request', [
            'tenant_id' => $tenant->id,
            'endpoint' => $endpoint,
        ]);

        try {
            $response = Http::withHeaders([
                'X-Shopify-Access-Token' => $token,
                'Content-Type' => 'application/json',
            ])
                ->timeout(StoreTimeout::seconds(30))
                ->post($endpoint, [
                    'query' => $query,
                    'variables' => $variables,
                ]);
        } catch (\Throwable $e) {
            Log::error('Shopify Admin API connection error', [
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);
            throw new \RuntimeException('Shopify Admin API connection error: '.$e->getMessage(), 0, $e);
        }

        if (! $response->ok()) {
            Log::error('Shopify Admin API non-OK response', [
                'tenant_id' => $tenant->id,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            $message = 'Shopify Admin API returned '.$response->status();

            throw in_array($response->status(), [401, 403], true) ? new ShopifyAuthException($message) : new \RuntimeException($message);
        }

        $json = $response->json();

        if (! empty($json['errors'])) {
            Log::error('Shopify Admin GraphQL errors', [
                'tenant_id' => $tenant->id,
                'errors' => $json['errors'],
            ]);
            $denied = collect($json['errors'])->contains(fn ($error): bool => ($error['extensions']['code'] ?? null) === 'ACCESS_DENIED');
            $message = 'Shopify Admin GraphQL errors: '.json_encode($json['errors']);

            throw $denied ? new ShopifyAuthException($message) : new \RuntimeException($message);
        }

        return $json['data'] ?? [];
    }

    private function buildShopifyAddress(array $address): array
    {
        return [
            'firstName' => $address['first_name'] ?? '',
            'lastName' => $address['last_name'] ?? '',
            'address1' => $address['address1'] ?? '',
            'address2' => $address['address2'] ?? '',
            'city' => $address['city'] ?? '',
            // The free-text area goes where Shopify has room for it; saved addresses do the same.
            'company' => $address['province'] ?? '',
            'provinceCode' => $address['province_code'] ?? '',
            'countryCode' => $address['country_code'] ?? 'AE',
            'zip' => $address['zip'] ?? '',
            'phone' => $address['phone'] ?? '',
        ];
    }

    /**
     * Format phone number for Shopify E.164 format.
     * Returns null if phone is empty or invalid.
     */
    private function formatPhoneForShopify(?string $phone): ?string
    {
        if (empty($phone)) {
            return null;
        }

        // Remove all non-digit characters except leading +
        $cleaned = preg_replace('/[^\d+]/', '', $phone);

        // If it starts with +, keep it
        if (str_starts_with($cleaned, '+')) {
            return $cleaned;
        }

        // If it's just digits, assume it needs a + prefix
        // For UAE numbers starting with 971, add +
        if (str_starts_with($cleaned, '971')) {
            return '+'.$cleaned;
        }

        // For numbers starting with 0, assume local UAE number
        if (str_starts_with($cleaned, '0')) {
            return '+971'.substr($cleaned, 1);
        }

        // For 9-digit numbers (UAE mobile without country code), add +971
        if (strlen($cleaned) === 9 && str_starts_with($cleaned, '5')) {
            return '+971'.$cleaned;
        }

        // If we have a reasonable length number, prefix with +
        if (strlen($cleaned) >= 10) {
            return '+'.$cleaned;
        }

        // Invalid phone - return null to skip it
        return null;
    }

    /**
     * List the store's collections (for the onboarding categories step).
     *
     * @return array<int, array{id:string, title:string, handle:?string, image_url:?string}>
     */
    public function getCollections(Tenant $tenant, int $limit = 100): array
    {
        $query = <<<'GRAPHQL'
            query GetCollections($first: Int!) {
                collections(first: $first, sortKey: TITLE) {
                    edges {
                        node {
                            id
                            title
                            handle
                            image { url }
                        }
                    }
                }
            }
        GRAPHQL;

        $data = $this->adminGraphql($tenant, $query, ['first' => $limit]);

        return collect($data['collections']['edges'] ?? [])
            ->map(fn (array $edge): array => [
                'id' => $edge['node']['id'] ?? null,
                'title' => $edge['node']['title'] ?? '',
                'handle' => $edge['node']['handle'] ?? null,
                'image_url' => $edge['node']['image']['url'] ?? null,
            ])
            ->filter(fn (array $c): bool => ! empty($c['id']))
            ->values()
            ->all();
    }

    /**
     * Find the GID of a menu by handle, or null if it doesn't exist.
     */
    public function getMenuIdByHandle(Tenant $tenant, string $handle): ?string
    {
        $query = <<<'GRAPHQL'
            query GetMenus($first: Int!, $after: String) {
                menus(first: $first, after: $after) {
                    edges { node { id handle } }
                    pageInfo { hasNextPage endCursor }
                }
            }
        GRAPHQL;

        $after = null;
        $pages = 0;

        // Walk every page: a store with many menus must never get a second menu with this handle.
        // The page cap and the repeated-cursor check stop a misbehaving answer from looping forever.
        do {
            if (++$pages > 20) {
                break;
            }

            $menus = $this->adminGraphql($tenant, $query, ['first' => 250, 'after' => $after])['menus'] ?? [];

            foreach ($menus['edges'] ?? [] as $edge) {
                if (($edge['node']['handle'] ?? null) === $handle) {
                    return $edge['node']['id'] ?? null;
                }
            }

            $next = ($menus['pageInfo']['hasNextPage'] ?? false) ? ($menus['pageInfo']['endCursor'] ?? null) : null;
            $after = $next === $after ? null : $next;
        } while ($after !== null);

        return null;
    }

    /**
     * Create or update the `flutter-menu` from a list of collections (ordered). The menu's items are replaced by the list.
     *
     * @param  array<int, array{id:string, title:string}>  $collections
     * @return array{menu_id:string}
     *
     * @throws \RuntimeException on userErrors
     */
    public function upsertFlutterMenu(Tenant $tenant, array $collections, string $handle = 'flutter-menu', string $title = 'Flutter Menu'): array
    {
        $items = collect($collections)
            ->filter(fn (array $c): bool => ! empty($c['id']))
            ->map(fn (array $c): array => [
                'title' => $c['title'] !== '' ? $c['title'] : 'Collection',
                'type' => 'COLLECTION',
                'resourceId' => $c['id'],
            ])
            ->values()
            ->all();

        $existingId = $this->getMenuIdByHandle($tenant, $handle);

        if ($existingId) {
            $mutation = <<<'GRAPHQL'
                mutation menuUpdate($id: ID!, $title: String!, $handle: String!, $items: [MenuItemUpdateInput!]!) {
                    menuUpdate(id: $id, title: $title, handle: $handle, items: $items) {
                        menu { id handle }
                        userErrors { field message }
                    }
                }
            GRAPHQL;

            $data = $this->adminGraphql($tenant, $mutation, [
                'id' => $existingId,
                'title' => $title,
                'handle' => $handle,
                'items' => $items,
            ]);

            $this->assertNoMenuErrors($data['menuUpdate'] ?? [], $tenant);

            return ['menu_id' => $data['menuUpdate']['menu']['id'] ?? $existingId];
        }

        $mutation = <<<'GRAPHQL'
            mutation menuCreate($title: String!, $handle: String!, $items: [MenuItemCreateInput!]!) {
                menuCreate(title: $title, handle: $handle, items: $items) {
                    menu { id handle }
                    userErrors { field message }
                }
            }
        GRAPHQL;

        $data = $this->adminGraphql($tenant, $mutation, [
            'title' => $title,
            'handle' => $handle,
            'items' => $items,
        ]);

        $this->assertNoMenuErrors($data['menuCreate'] ?? [], $tenant);

        return ['menu_id' => $data['menuCreate']['menu']['id'] ?? ''];
    }

    private function assertNoMenuErrors(array $payload, Tenant $tenant): void
    {
        $errors = $payload['userErrors'] ?? [];

        if (! empty($errors)) {
            Log::error('Shopify flutter-menu upsert userErrors', [
                'tenant_id' => $tenant->id,
                'errors' => $errors,
            ]);

            throw new \RuntimeException('Shopify menu error: '.json_encode($errors));
        }
    }
}
