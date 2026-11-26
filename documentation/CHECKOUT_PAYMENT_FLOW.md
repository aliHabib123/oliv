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

### 2b. Apple Pay / Google Pay (instead of Record Payment)

**Endpoint:** `POST /v1/checkout/wallet-pay` (card 3.9; contract `contracts/checkout/v1`)

The wallet sheet gives the app a token; the server charges it, so there is no PSP SDK step and no record-payment call.

```json
{
  "session_id": "uuid-here",
  "psp_type": "tap",
  "wallet": "apple_pay",
  "token": { "paymentData": { "version": "EC_v1", "data": "...", "signature": "...", "header": { "...": "..." } }, "paymentMethod": { "...": "..." } }
}
```

- Google Pay: `token` is `paymentMethodData.tokenizationData.token`, the JSON string as Google returns it.
- Which PSP takes which wallet, with the Apple merchant id and the Google Pay gateway ids: `/v1/payment-settings` `payment_methods[].wallets`. Today: Tap (Apple Pay, Google Pay), APS (Apple Pay). Others answer `422 wallet_not_supported`.
- The amount is always the session's. Tap: wallet token -> `POST /v2/tokens` -> charge in major units. APS: `PURCHASE` with `digital_wallet=APPLE_PAY`, amount in minor units, a new merchant reference per attempt.
- `200 {ok, transaction_id, status, psp_type, wallet, redirect_url}`: `captured`/`authorized` -> call confirm. `pending` -> open `redirect_url` (3-D Secure), then confirm.
- `402 payment_declined`: session stays open, the shopper can try again (only explicit PSP declines fail an attempt). `502 psp_error`: setup problem. `409 session_not_payable` / `payment_in_progress`.
- `503 psp_unavailable` (Retry-After): the PSP was unreachable or its answer to the charge unclear. The attempt stays `pending` under our reference (`yc_...`, flag `outcome_unknown`). The next wallet-pay for the session first looks it up (Tap: charge list by `reference.transaction`; APS: CHECK_STATUS by `merchant_reference`): paid there -> that is the answer, no second charge; not found -> failed and charged again, but only 90 s after the attempt (it may still be in flight). Confirm on a Tap attempt like this looks it up the same way.
- One payment per session: a repeat call answers the payment already on it; a 3-D Secure payment still pending is asked again first (failed or abandoned at the PSP: the new token is charged). No new charge with under 2 minutes left on the session (`409 session_expiring`). Tokens are never logged or stored.
- Tap callbacks find their transaction by charge id, or for an unsettled wallet attempt by `reference.transaction`.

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
  "order_id": "gid://shopify/Order/123",
  "order_number": "#1001",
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
| **Tamara** | BNPL | WebView redirect; the server creates the checkout (below) |

### Tamara (card 3.11)

The app never holds Tamara's token. After step 1 it calls `POST /v1/payments/tamara/initialize {session_id, language?}`:
the server builds the Tamara order from the session (amount, lines priced by the store, consumer, addresses, return and
notification URLs), calls Tamara with the client's server-side token, records a pending payment and answers
`{transaction_id, order_id, checkout_url}`. A repeat call answers the same open checkout. The app opens `checkout_url`,
and on a `checkout.return_urls.tamara` page calls confirm (step 4). `record-payment` refuses a Tamara order the server did
not create. Contract: `contracts/payments/v1`.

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
