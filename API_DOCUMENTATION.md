# 📱 Mobile API Documentation

Base URL: `https://yourdomain.com/api`

## 🔐 Authentication

All requests require these headers:

```
X-App-Key: {your-app-key}
```

Optional headers for authenticated users:
```
X-Customer-Token: {token from /v1/customer/login, signup or token/renew}
X-Device-ID: {unique-device-id}
```

---

## 📄 Content & Configuration APIs

### 1. Get App Configuration

Get all app settings including logo, colors, social media, policies, e-commerce settings, and add-ons.

**Endpoint:** `GET /v1/app-config`

**Headers:**
```
X-App-Key: required
```

**Response:**
```json
{
  "ok": true,
  "config": {
    "basic": {
      "app_name": "My Store",
      "app_logo": "https://...",
      "app_description": "..."
    },
    "contact": {
      "phone": "+1234567890",
      "email": "support@store.com",
      "address": "123 Main St"
    },
    "social_media": {
      "facebook": "https://facebook.com/store",
      "instagram": "https://instagram.com/store",
      "twitter": "https://twitter.com/store"
    },
    "static_pages": {
      "privacy_policy_url": "https://...",
      "return_policy_url": "https://...",
      "shipping_policy_url": "https://...",
      "payment_policy_url": "https://...",
      "about_us_url": "https://..."
    },
    "ecommerce": {
      "shipping_promise": "Free shipping on orders over $50",
      "payment_options_image": "https://storage.../payment-methods.jpg",
      "tabby_enabled": true,
      "tabby_text": "Split in 4. No interest, no fees",
      "tamara_enabled": true,
      "tamara_text": "Pay in 3 easy installments"
    },
    "addons": {
      "whatsapp_chat_number": "+1234567890"
    }
  }
}
```

---

### 2. Get Payment Settings

Get Shopify payment settings including accepted card brands, currency, and supported digital wallets.

**Endpoint:** `GET /v1/payment-settings`

**Headers:**
```
X-App-Key: required
```

**Response:**
```json
{
  "ok": true,
  "payment_settings": {
    "acceptedCardBrands": ["VISA", "MASTERCARD", "AMEX"],
    "cardVaultUrl": "https://vault.shopify.com/...",
    "countryCode": "US",
    "currencyCode": "USD",
    "enabledPresentmentCurrencies": ["USD", "EUR"],
    "shopifyPaymentsAccountId": "gid://shopify/ShopifyPaymentsAccount/12345",
    "supportedDigitalWallets": ["APPLE_PAY", "GOOGLE_PAY"]
  }
}
```

---

### 3. Get Tenant Addons

Get list of active addons subscribed by the tenant with their keys for feature checking.

**Endpoint:** `GET /v1/addons`

**Headers:**
```
X-App-Key: required
```

**Response:**
```json
{
  "ok": true,
  "addons": [
    {
      "id": 1,
      "name": "WhatsApp Integration",
      "key": "whatsapp_integration",
      "description": "Enable WhatsApp chat support",
      "price": "29.99",
      "subscribed_at": "2024-01-15T10:30:00Z",
      "expires_at": "2025-01-15T10:30:00Z"
    },
    {
      "id": 2,
      "name": "Advanced Analytics",
      "key": "advanced_analytics",
      "description": "Get detailed insights and reports",
      "price": "49.99",
      "subscribed_at": "2024-01-20T14:00:00Z",
      "expires_at": null
    }
  ]
}
```

**Usage:**
Use the `key` field to check for specific features in your app:
```javascript
const hasWhatsApp = addons.some(addon => addon.key === 'whatsapp_integration');
if (hasWhatsApp) {
  // Show WhatsApp chat button
}
```

---

### 4. Get Introduction Page

Get introduction/onboarding page content with banner, title, and features.

**Endpoint:** `GET /v1/introduction`

**Headers:**
```
X-App-Key: required
```

**Response:**
```json
{
  "ok": true,
  "intro": {
    "banner_image": "https://storage.../banner.jpg",
    "welcome_title": "WELCOME",
    "welcome_text": "Welcome to our store...",
    "feature_sections": [
      {
        "section_title": "WHY CHOOSE US?",
        "items": [
          {
            "icon": "https://storage.../icon1.png",
            "title": "FREE DELIVERY"
          },
          {
            "icon": "https://storage.../icon2.png",
            "title": "EASY RETURNS"
          }
        ]
      }
    ]
  }
}
```

---

### 5. Get Home Screen (v2)

Theme plus ordered sections. Shape: `contracts/home/v2/home.schema.json`; full examples in `contracts/fixtures/home-v2/`.
Sections are already filtered to visible, inside their schedule and allowed by the client's theme (with its per-type caps).

**Endpoint:** `GET /v1/home`

**Query:** `category` (optional) — category handle; falls back to the default layout.

**Response:**
```json
{
  "ok": true,
  "version": 2,
  "theme": { "key": "fashion", "version": 1, "name": "Fashion", "tokens": {}, "image_ratios": {}, "allowed_sections": [], "default_order": [] },
  "sections": [
    { "id": "sec_1", "type": "product_rail", "version": 1, "visible": true, "props": { "source": { "type": "newest" }, "limit": 10 } }
  ]
}
```

---

## 🛒 Cart APIs

Every cart endpoint answers `{ "ok": true, "data": <cart> }`, the platform-neutral cart (Swagger `CommerceCart`);
`data` is `null` when the shopper has no cart. Money is in minor units (`{ "amount": 14900, "currency": "AED" }` is AED 149.00).
Each line carries its variant (price, compare-at price, `available`, `quantity_available`, `options`, image) and its product id, title and image.

### 4. Add to Cart

Add a product variant to the cart.

**Endpoint:** `POST /v1/cart/add`

**Headers:**
```
X-App-Key: required
X-Customer-Token: optional (for signed-in shoppers)
X-Device-ID: required (for guest tracking)
```

**Request Body:**
```json
{
  "product_id": "gid://shopify/Product/123",
  "variant_id": "gid://shopify/ProductVariant/456",
  "quantity": 2,
  "attributes": {
    "custom_field": "value"
  }
}
```

**Response:**
```json
{
  "ok": true,
  "data": {
    "id": "gid://shopify/Cart/abc123",
    "total_quantity": 2,
    "subtotal": { "amount": 5998, "currency": "USD" },
    "total": { "amount": 5998, "currency": "USD" },
    "lines": [
      {
        "id": "gid://shopify/CartLine/xyz",
        "quantity": 2,
        "total": { "amount": 5998, "currency": "USD" },
        "product_id": "gid://shopify/Product/123",
        "product_title": "Product Name",
        "product_slug": "product-name",
        "product_image": { "url": "https://cdn.shopify.com/.../product.jpg", "alt": null, "width": null, "height": null },
        "variant": {
          "id": "gid://shopify/ProductVariant/456",
          "title": "M / Blue",
          "price": { "amount": 2999, "currency": "USD" },
          "available": true,
          "compare_at_price": { "amount": 3999, "currency": "USD" },
          "sku": "PROD-M-BLUE",
          "options": { "Size": "M", "Color": "Blue" },
          "image": null,
          "quantity_available": 100,
          "pack_size": null
        }
      }
    ]
  }
}
```

**Error Response:**
```json
{
  "ok": false,
  "error": "Error message"
}
```

---

### 5. Remove from Cart

Remove a line item from the cart.

**Endpoint:** `POST /v1/cart/remove`

**Headers:**
```
X-App-Key: required
X-Customer-Token: optional
X-Device-ID: required
```

**Request Body:**
```json
{
  "line_id": "gid://shopify/CartLine/xyz"
}
```

**Response:**
```json
{
  "ok": true,
  "data": { "id": "gid://shopify/Cart/abc123", "total_quantity": 1, "subtotal": { "amount": 2999, "currency": "USD" }, "total": { "amount": 2999, "currency": "USD" }, "lines": [] }
}
```
Same `data` cart as in Add to Cart.

---

### 6. Update Cart Line

Update quantity of a cart line item.

**Endpoint:** `POST /v1/cart/update`

**Headers:**
```
X-App-Key: required
X-Customer-Token: optional
X-Device-ID: required
```

**Request Body:**
```json
{
  "line_id": "gid://shopify/CartLine/xyz",
  "quantity": 5
}
```

**Response:**
```json
{
  "ok": true,
  "data": { "id": "gid://shopify/Cart/abc123", "total_quantity": 1, "subtotal": { "amount": 2999, "currency": "USD" }, "total": { "amount": 2999, "currency": "USD" }, "lines": [] }
}
```
Same `data` cart as in Add to Cart.

---

### 7. Get Cart

Retrieve current cart state.

**Endpoint:** `GET /v1/cart`

**Headers:**
```
X-App-Key: required
X-Customer-Token: optional
X-Device-ID: required
```

**Response:**
```json
{
  "ok": true,
  "data": { "id": "gid://shopify/Cart/abc123", "total_quantity": 1, "subtotal": { "amount": 2999, "currency": "USD" }, "total": { "amount": 2999, "currency": "USD" }, "lines": [] }
}
```
Same `data` cart as in Add to Cart.

**If no cart exists:**
```json
{
  "ok": true,
  "data": null
}
```

---

## � Native Checkout API (Mobile SDK)

Native checkout flow for in-app payments using PSPs like APS (Amazon Payment Services) and Tap.

### Create Checkout Session

Create a checkout session for native mobile payment processing.

**Endpoint:** `POST /v1/checkout/session`

**Headers:**
```
X-App-Key: required
Idempotency-Key: required (UUID)
```

**Request Body (Option 1 - with cart_id, recommended):**
```json
{
  "cart_id": "gid://shopify/Cart/abc123?key=xyz",
  "customer": {
    "email": "customer@example.com",
    "phone": "+971501234567"
  },
  "shipping_address": {
    "first_name": "John",
    "last_name": "Doe",
    "address1": "123 Main Street",
    "city": "Dubai",
    "country_code": "AE",
    "zip": "12345"
  },
  "amount": 240.00,
  "currency": "AED"
}
```

**Request Body (Option 2 - with line_items):**
```json
{
  "line_items": [
    {
      "variant_id": "gid://shopify/ProductVariant/42617526059051",
      "quantity": 2
    }
  ],
  "customer": {
    "email": "customer@example.com",
    "phone": "+971501234567"
  },
  "shipping_address": {
    "first_name": "John",
    "last_name": "Doe",
    "address1": "123 Main Street",
    "city": "Dubai",
    "country_code": "AE",
    "zip": "12345"
  },
  "amount": 240.00,
  "currency": "AED",
  "cart_id": "gid://shopify/Cart/abc123?key=xyz"
}
```

**Parameters:**
- `cart_id` (optional): Shopify cart ID - **if provided without line_items, items are fetched from cart automatically. Cart is cleared after successful payment.**
- `line_items` (optional): Array of items to purchase - **required if cart_id not provided**
- `customer` (required): Customer email and phone
- `shipping_address` (required): Shipping address details
- `amount` (required): Total order amount
- `currency` (required): 3-letter currency code (e.g., AED, USD)

**Note:** Either `cart_id` or `line_items` must be provided. Using `cart_id` alone is recommended as it automatically fetches items and enables cart clearing.

**Response:**
```json
{
  "ok": true,
  "session_id": "550e8400-e29b-41d4-a716-446655440000",
  "amount": "240.00",
  "currency": "AED",
  "expires_at": "2026-01-15T12:30:00+00:00"
}
```

---

### Record Payment Transaction

Record a payment transaction from the mobile SDK after processing payment.

**Endpoint:** `POST /v1/checkout/record-payment`

**Headers:**
```
X-App-Key: required
```

**Request Body:**
```json
{
  "session_id": "550e8400-e29b-41d4-a716-446655440000",
  "psp_type": "aps",
  "psp_transaction_id": "169996200030488818"
}
```

**Parameters:**
- `session_id` (required): The checkout session UUID
- `psp_type` (required): Payment provider - `tap` or `aps`
- `psp_transaction_id` (required): Transaction ID from PSP (charge_id for Tap, fort_id for APS)

**Response:**
```json
{
  "ok": true,
  "transaction_id": 123,
  "status": "pending"
}
```

---

### Confirm Checkout

Confirm the checkout after payment is processed. This verifies the payment with the PSP and creates the Shopify order.

**Endpoint:** `POST /v1/checkout/confirm`

**Headers:**
```
X-App-Key: required
```

**Request Body:**
```json
{
  "session_id": "550e8400-e29b-41d4-a716-446655440000"
}
```

**Success Response:**
```json
{
  "ok": true,
  "order_id": "gid://shopify/Order/5678901234567",
  "order_number": "#1001",
  "status": "order_created"
}
```

**Payment Not Authorized Response (402):**
```json
{
  "ok": false,
  "error": "Payment not authorized",
  "psp_status": "failed"
}
```

**Payment Provider Unavailable Response (503):**

Returned when the payment provider could not be reached (timeout, connection error or provider 5xx). This is not a refusal: the session stays open, so call confirm again after the `Retry-After` header (seconds, also in `retry_after`).
```json
{
  "ok": false,
  "error": "psp_unavailable",
  "message": "The payment provider could not be reached. Try again shortly.",
  "retry_after": 5
}
```

**Payment Pending Response (409):**

The payment provider still reports the payment as pending. The session stays open; call confirm again after `Retry-After` seconds, at most 10 times. Once the session expires (30 minutes after creation) confirm answers `402` with `"error": "payment_expired"`, which is final.
```json
{
  "ok": false,
  "error": "payment_pending",
  "message": "The payment is still being processed. Try again shortly.",
  "retry_after": 5
}
```

**Payment Provider Error Response (502):**

The client's payment setup is broken (gateway disabled or incomplete, credentials or signature refused by the provider) or the provider returned a status staff must check (unknown, refund or void failed, partially refunded). Not the shopper's decline. Show a contact-the-store message; details are logged for staff.
```json
{
  "ok": false,
  "error": "psp_error",
  "message": "The payment could not be verified. Please contact the store."
}
```

**Order Processing Response (202):**
```json
{
  "ok": true,
  "status": "processing",
  "message": "Order creation queued for retry"
}
```

---

### Native Checkout Flow

1. **Create Session** → `POST /v1/checkout/session` with cart_id
2. **Process Payment** → Use mobile SDK (APS/Tap) with session details
3. **Record Payment** → `POST /v1/checkout/record-payment` with PSP transaction ID
4. **Confirm Order** → `POST /v1/checkout/confirm` - verifies payment, creates order, clears cart

---

## 💳 Tap Payment Integration

Tap Payments integration for card payments, Apple Pay, and Google Pay.

### Generate Hash for Tap SDK

Generate an HMAC-SHA256 hash required for Tap SDK authentication. The hash is computed server-side using the secret key.

**Endpoint:** `POST /v1/payments/tap/hash`

**Headers:**
```
X-App-Key: required
Content-Type: application/json
```

**Request Body:**
```json
{
  "session_id": "550e8400-e29b-41d4-a716-446655440000",
  "amount": "118.00",
  "currency": "AED",
  "transaction_reference": "yottocode_1776077904637",
  "post_url": ""
}
```

**Parameters:**
- `session_id` (required): The checkout session the card payment is for. It must belong to the client and be payable (pending or payment_initiated, not expired), else 404 / 409.
- `amount` (required): Payment amount formatted to 2 decimal places (e.g., "118.00")
- `currency` (required): 3-letter ISO currency code uppercase (e.g., "AED")
- `transaction_reference` (optional): Unique transaction reference from the app (e.g., "yottocode_1776077904637")
- `post_url` (optional): Webhook URL or empty string

**Response:**
```json
{
  "ok": true,
  "hash": "a1b2c3d4e5f6..."
}
```

**422** `provider_not_available_in_country` (card 9.5): the client doesn't show Tap in the session's country; hide Tap.
```json
{ "ok": false, "error": "provider_not_available_in_country", "message": "Tap Payments is not available in DE.", "country": "DE" }
```

**Error Response:**
```json
{
  "ok": false,
  "error": "Tap payment not configured for this tenant"
}
```

---

### Initialize Tap Payment

Initialize a Tap payment session and get a payment URL for redirect-based checkout.

**Endpoint:** `POST /v1/payments/tap/initialize`

**Headers:**
```
X-App-Key: required
Content-Type: application/json
```

**Request Body:**
```json
{
  "session_id": "a8636002-dfc4-4822-b287-46613b3d5c56"
}
```

**Response:**
```json
{
  "ok": true,
  "charge_id": "chg_TS01A1234567890",
  "payment_url": "https://checkout.tap.company/...",
  "psp_type": "tap"
}
```

---

### Verify Tap Payment

Verify the status of a Tap payment.

**Endpoint:** `POST /v1/payments/tap/verify/{charge_id}`

**Headers:**
```
X-App-Key: required
```

**Response:**
```json
{
  "ok": true,
  "status": "authorized",
  "charge_id": "chg_TS01A1234567890"
}
```

**Status values:** `authorized`, `captured`, `failed`, `pending`

---

### Apple Pay / Google Pay

Wallet payments (Tap and APS) go through `POST /v1/checkout/wallet-pay` (see `contracts/checkout/v1`). The old
`POST /v1/payments/tap/apple-pay`, `/v1/payments/aps/apple-pay` and `/v1/payments/aps/apple-pay/session` were removed
in card 3.13, with the APS hosted page (`/v1/payments/aps/initialize`, `/v1/payments/aps/charge`).

---

### Tap Payment Flow (Mobile SDK)

1. **Create Session** → `POST /v1/checkout/session`
2. **Get Public Key** → From `/v1/payment-settings` response
3. **Generate Hash** → `POST /v1/payments/tap/hash` with session_id, amount, currency
4. **Initialize Tap SDK** → Use public_key and hash from backend
5. **Process Payment** → Tap SDK handles card entry / Apple Pay / Google Pay
6. **Record Payment** → `POST /v1/checkout/record-payment` with `psp_type: "tap"` and `charge_id`
7. **Confirm Order** → `POST /v1/checkout/confirm`

---

## 🔔 Push Notification APIs

### 10. Register Device Token

Register the app install's Firebase Cloud Messaging (FCM) registration token for push notifications. Register again whenever FCM issues a new token.

**Endpoint:** `POST /v1/device-tokens/register`

**Headers:**
```
X-App-Key: required
X-Customer-Token: optional, the signed-in shopper's token (links the device to them)
```

**Request Body:**
```json
{
  "push_token": "fYc3TQkWR0y9kq2xV7mN4b:APA91bHk2Zq8...",
  "provider": "firebase",
  "platform": "ios",
  "device_type": "iPhone 13 Pro",
  "app_version": "1.0.0",
  "metadata": {
    "device_name": "John's iPhone",
    "os_version": "17.2"
  }
}
```

**Parameters:**
- `push_token` (required): The FCM registration token
- `provider` (optional): only `firebase` (the default); any other value is 422
- `platform` (optional): `ios` or `android`
- `device_type` (optional): Device model name
- `app_version` (optional): App version number
- `metadata` (optional): Additional device information

A valid `X-Customer-Token` links the device to that shopper; without it, or with an invalid one, the device is
registered unlinked (never an error). `user_id` is no longer accepted and is ignored if sent. Contract: `contracts/devices/v1`.

**Response:**
```json
{
  "success": true,
  "message": "Device token registered successfully",
  "data": {
    "id": 123,
    "push_token": "fYc3TQkWR0y9kq2xV7mN4b:APA91bHk2Zq8...",
    "provider": "firebase",
    "customer_linked": false,
    "registered_at": "2026-01-24T12:23:45.000000Z"
  }
}
```

**Error Response:**
```json
{
  "success": false,
  "message": "Validation failed",
  "errors": {
    "push_token": ["The push token field is required."]
  }
}
```

---

### 11. Unregister Device Token

Remove a device token when user logs out or uninstalls app.

**Endpoint:** `POST /v1/device-tokens/unregister`

**Headers:**
```
X-App-Key: required
```

**Request Body:**
```json
{
  "push_token": "abc123def456..."
}
```

**Response:**
```json
{
  "success": true,
  "message": "Device token unregistered successfully"
}
```

**Notes:**
- Tokens are automatically updated if the same token is registered again
- Token registration should happen on app launch and after user login
- Unregister token on logout or app uninstall
- Supports multiple devices per user

---

## 🔄 User Flow Examples

### Guest User Flow

1. **App Launch** → Call `/v1/app-config` and `/v1/introduction`
2. **Browse Products** → Use Shopify Storefront API
3. **Add to Cart** → `POST /v1/cart/add` with `X-Device-ID` only
4. **View Cart** → `GET /v1/cart`
5. **Checkout** → Native checkout: `POST /v1/checkout/session`, pay with the PSP SDK, `POST /v1/checkout/record-payment`, `POST /v1/checkout/confirm`

### Logged-in User Flow

1. **Login** → `POST /v1/customer/login` returns a token
2. **Add to Cart** → `POST /v1/cart/add` with `X-Customer-Token` + `X-Device-ID`
3. **Checkout** → Token automatically associates customer with order
4. **Complete Order** → Customer email tracked in analytics

---

## 📊 Data Tracking

All cart and checkout operations are automatically logged for analytics:
- Which products are added to cart
- Order completion (via webhooks)
- Customer identification (logged-in vs guest)
- Device tracking for guest users

---

## ⚠️ Important Notes

### Product vs Variant IDs

- **Always use variant IDs** for cart operations
- Every product has at least one variant (even "simple" products)
- Variants come with the product from `/v1/catalog/product`

### Cart State

- Carts are stored in both your database and Shopify
- Cart syncs with Shopify on every operation
- Cart automatically created on first add to cart

### Checkout Flow

- Checkout is native (see Native Checkout API); the order is created on `/v1/checkout/confirm`

### Headers

- `X-App-Key`: Required for all requests (tenant identification)
- `X-Customer-Token`: Optional, for signed-in shoppers
- `X-Device-ID`: Required for cart/checkout (UUID format recommended)

---

## 📦 Order APIs

### 10. Get Order Status

Get comprehensive order status including fulfillment, financial status, and tracking information.

**Endpoint:** `GET /v1/orders/{order_id}/status`

**Headers:**
```
X-App-Key: required
```

**Path Parameters:**
- `order_id`: Can be one of:
  - Full Shopify GID: `gid://shopify/Order/6348294619179`
  - Order name: `#1142`
  - Numeric ID: `6348294619179`

**Query:** `phone` or `email` on the order (one is required).

**Response:** `{ "ok": true, "data": <order> }`. `data` is the commerce order (Swagger `CommerceOrder`), the same object as
`/v1/customer/order` returns (`contracts/customer/v1/order.schema.json`; examples in `contracts/fixtures/customer-v1/order.*.json`).
```json
{
  "ok": true,
  "data": {
    "id": "gid://shopify/Order/6348294619179",
    "number": "#1142",
    "created_at": "2026-04-14T10:05:29Z",
    "payment_status": "paid",
    "fulfillment_status": "unfulfilled",
    "tracking_status": "order_placed",
    "total": { "amount": 24000, "currency": "AED" },
    "email": "customer@example.com",
    "shipping_address": { "first_name": "Ali", "last_name": "Habib", "address1": "123 Main St", "city": "Dubai", "country": "United Arab Emirates" },
    "lines": [{ "title": "Product Name", "quantity": 1, "total": { "amount": 24000, "currency": "AED" } }],
    "shipments": []
  }
}
```

**Status values:** `payment_status`, `fulfillment_status` and `tracking_status` (`order_placed`, `out_for_delivery`, `delivered`)
follow `contracts/customer/v1/common.schema.json`.

**Tracking status mapping used by API:**
- `order_placed`: no shipment yet
- `out_for_delivery`: at least one shipment exists and none are delivered yet
- `delivered`: at least one shipment has `delivered_at`

**Error Response (404):**
```json
{
  "ok": false,
  "error": "Order not found: gid://shopify/Order/123"
}
```

---

## 🐛 Error Handling

All endpoints return consistent error format:

```json
{
  "ok": false,
  "error": "Error message description"
}
```

Common HTTP status codes:
- `200`: Success
- `400`: Bad request (validation error)
- `404`: Resource not found
- `500`: Server error

---

## 🧪 Testing

Use these test endpoints:
1. Get config: `GET /v1/app-config`
2. Get a product and its variants: `GET /v1/catalog/product`
3. Add to cart: `POST /v1/cart/add`
4. Start checkout: `POST /v1/checkout/session`

Generate a random UUID for `X-Device-ID` during testing.

---

## 📞 Support

For questions or issues, contact your backend team.
