# Checkout & Payment API Flow

## Overview

The system supports a **SDK-based checkout flow** where the mobile app handles payment processing via PSP SDKs (Tap, Tabby, Tamara, APS).

---

## Recommended Flow

```
1. POST /v1/checkout/session 
   → Returns session_id
   
2. Mobile SDK processes payment
   → Returns charge_id/fort_id from PSP
   
3. POST /v1/checkout/record-payment
   → Records PaymentTransaction with psp_transaction_id
   
4. POST /v1/checkout/confirm
   → Verifies with PSP (double-check)
   → Creates Shopify order
   → Clears cart
   → Returns order details
```

---

## API Endpoints

### 1. Create Checkout Session

**Endpoint:** `POST /v1/checkout/session`

**Headers:**
- `X-App-Key` (required)
- `Idempotency-Key` (required, UUID)

**Request Body:**
```json
{
  "line_items": [
    {
      "variant_id": "gid://shopify/ProductVariant/123",
      "quantity": 1
    }
  ],
  "customer": {
    "email": "customer@example.com",
    "phone": "+971501234567"
  },
  "shipping_address": {
    "first_name": "John",
    "last_name": "Doe",
    "address1": "123 Main St",
    "city": "Dubai",
    "country_code": "AE",
    "zip": "12345"
  },
  "amount": "150.00",
  "currency": "AED"
}
```

**Response:**
```json
{
  "ok": true,
  "session_id": "uuid-here",
  "amount": "150.00",
  "currency": "AED",
  "expires_at": "2026-03-31T15:00:00+00:00"
}
```

---

### 2. Record Payment

**Endpoint:** `POST /v1/checkout/record-payment`

**Purpose:** Record the PSP transaction after mobile SDK completes payment.

**Request Body:**
```json
{
  "session_id": "uuid-here",
  "psp_type": "tap",
  "psp_transaction_id": "chg_xxxxxxxx"
}
```

**Parameters:**
- `session_id` - The checkout session UUID
- `psp_type` - Either `tap` or `aps`
- `psp_transaction_id` - The charge_id (Tap) or fort_id (APS) from the SDK

**Response:**
```json
{
  "ok": true,
  "transaction_id": 123,
  "status": "pending"
}
```

---

### 3. Confirm Checkout

**Endpoint:** `POST /v1/checkout/confirm`

**Request Body:**
```json
{
  "session_id": "uuid-here"
}
```

**What it does:**
1. Verifies payment with PSP (server-side double-check)
2. Creates Shopify order via Admin API
3. Marks order as paid
4. Clears the cart (TODO)
5. Returns order details

**Response:**
```json
{
  "ok": true,
  "shopify_order_id": "gid://shopify/Order/123",
  "shopify_order_name": "#1001",
  "status": "order_created"
}
```

**Other responses:**
- `402`: the payment provider declined, rejected, cancelled or expired the payment (`psp_status: "failed"`), does not know the transaction, or there is no payment to verify. `"error": "payment_expired"`: the payment was still pending when the session expired (30 minutes after creation). Final.
- `409` with `"error": "payment_pending"` and a `Retry-After` header: the provider still reports the payment as pending. The session stays open; call confirm again after `Retry-After` seconds, at most 10 times, then stop and tell the shopper the payment is still processing. After the session expires this becomes `402 payment_expired`. A `409` with `current_status` means the session can't be confirmed any more (failed or expired).
- `502` with `"error": "psp_error"`: the client's payment setup is broken (gateway disabled or incomplete, credentials or signature refused by the provider) or the provider returned a status staff must check (unknown, refund or void failed, partially refunded). Not the shopper's decline. Details are logged with the tenant id and PSP name.
- `503` with `"error": "psp_unavailable"` and a `Retry-After` header: the payment provider could not be reached (timeout, connection error or provider 5xx). The session stays open; call confirm again after `Retry-After` seconds, at most 10 times.
- `202` with `"status": "processing"`: payment verified, order creation in progress or queued for retry (also when another confirm for the same session is finishing it). Call confirm again to get the order.

---

## Session State Machine

```
pending
   ↓
payment_initiated
   ↓
awaiting_confirmation
   ↓
authorized
   ↓
captured
   ↓
order_created (terminal)

Any state → failed (terminal)
payment_initiated → expired (terminal)
```

---

## Supported PSPs

| PSP | Type | SDK Flow |
|-----|------|----------|
| **Tap** | Cards | ✅ Mobile SDK creates charge |
| **APS (PayFort)** | Cards | ✅ SDK with tokenization |
| **Tabby** | BNPL | WebView redirect |
| **Tamara** | BNPL | WebView redirect |

---

## TODO Items

- [x] Implement `/v1/checkout/record-payment` endpoint
- [x] Add Tap/APS verification to `verifyWithPsp()`
- [ ] Add cart clearing after order creation in `confirm()`
- [ ] Add Google Pay support

---

## Related Files

- `app/Http/Controllers/Api/CheckoutSessionController.php`
- `app/Services/Checkout/CheckoutSessionService.php`
- `app/Models/CheckoutSession.php`
- `app/Models/PaymentTransaction.php`

---

## Notes

- **Idempotency:** Both session creation and confirm are idempotent
- **Fallback:** If Shopify order creation fails, it's queued for retry via `CreateShopifyOrderJob`
- **Session expiry:** Sessions expire after 30 minutes
