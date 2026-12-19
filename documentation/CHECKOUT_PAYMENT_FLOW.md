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
- `503 psp_unavailable` (Retry-After): the PSP was unreachable or its answer to the charge unclear. The attempt stays `pending` under our reference (`yc_...`, flag `outcome_unknown`). The next wallet-pay for the session first looks it up (Tap: charge list by `reference.transaction`; APS: CHECK_STATUS by `merchant_reference`): paid there -> that is the answer, no second charge; not found -> failed and charged again, but only 90 s after the attempt (it may still be in flight). Confirm on a Tap attempt like this looks it up the same way, and `checkout:expire-sessions` settles one left on an expired session the same way (paid -> order; declined or not found -> attempt failed, session expired; lookup down -> asked again, flagged for staff at the cap). The attempt carries `outcome_unknown` from creation until the PSP answers clearly, so an unexpected error during the charge also leaves it pending (503), never failed (card 3.13).
- One payment per session: a repeat call answers the payment already on it; a 3-D Secure payment still pending is asked again first (failed or abandoned at the PSP: the new token is charged). No new charge with under 2 minutes left on the session (`409 session_expiring`). Tokens are never logged or stored.
- Tap callbacks find their transaction by charge id, or for an unsettled wallet attempt by `reference.transaction`. A declined, cancelled or abandoned (3-D Secure) callback for a wallet attempt fails that attempt only; the session stays open for another wallet-pay (card 3.13).
- Tap callbacks and `/v1/payments/tap/initialize` write only a whitelist of charge fields to `psp_session_data` (card 3.16; `TapService::CHARGE_FIELDS`): `id`, `status`, `amount`, `currency`, `threeDSecure`, `reference.{transaction,order,payment,gateway,acquirer,track}`, `response.{code,message}`, `transaction.{created,url}`, scalar values only. Nothing reads them; they are kept for staff. The fields the server writes (`wallet`, `wallet_reference`, `outcome_unknown`, `redirect_url`, `psp_status`) are never overwritten by a callback, and card and customer details from the callback are not stored.
- Paid answers are recorded with `recordPaid()` like record-payment; paid on a session closed meanwhile -> `paidOnClosedSession()` (order placed, staff alerted).
- The old `/v1/payments/tap/apple-pay`, `/v1/payments/aps/apple-pay`, `/aps/apple-pay/session` and the APS hosted page `/v1/payments/aps/initialize` were removed in card 3.13.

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
| **Stripe** | Cards, Apple Pay, Google Pay | Stripe payment sheet; the server creates the PaymentIntent (below) |
| **PayPal** | PayPal wallet | Approval page in a secure in-app browser; the server creates and captures the order (below) |

### Tamara (card 3.11)

The app never holds Tamara's token. After step 1 it calls `POST /v1/payments/tamara/initialize {session_id, language?}`:
the server builds the Tamara order from the session (amount, lines priced by the store, consumer, addresses, return and
notification URLs), calls Tamara with the client's server-side token, records a pending payment and answers
`{transaction_id, order_id, checkout_url}`. A repeat call answers the same open checkout. The app opens `checkout_url`,
and on a `checkout.return_urls.tamara` page calls confirm (step 4). `record-payment` refuses a Tamara order the server did
not create. Contract: `contracts/payments/v1`.

### payment_pending: who it waits for (card 10.8)

Confirm's (and Tap verify's) 409 `payment_pending` carries `waiting_for` (`contracts/checkout/v1/payment_pending`).
`shopper`: the provider says the shopper has not approved or completed the payment, so nothing can have been taken
(`PspPaymentStatus::$waitingForShopper`, set by `forShopper()`): PayPal `CREATED`/`SAVED`/`PAYER_ACTION_REQUIRED`,
Stripe `requires_payment_method`/`requires_confirmation`/`requires_action`, Tamara `new`, Tabby `created`/`new`. The
app may let the shopper pay again or choose another method. `provider` in every other case: processing, a PayPal
capture `PENDING`, a paid answer without a checkable amount (`PaymentVerifier::UNCLEAR`), Tap, anything unknown; money
may have been taken, so the app keeps asking and offers no other payment.

### Paid after expiry (card 10.8)

A payment recorded paid only after its session's `expires_at` (confirm had answered `payment_pending` or
`payment_expired`, the reconciler kept asking, or a webhook came late) still gets its order, but the app may already
have let the shopper pay again on a new checkout. Staff get "Paid after expiry — check for a second order from the same
shopper", listing the shopper's other paid checkouts (same cart, customer, phone or own email; authorized, captured or
order_created; started from an hour before this one). A session that was flagged gets this in its "Flagged checkout is
now paid" alert instead (one alert); a session already expired or failed gets it in its "Payment completed on a closed
checkout" alert.

### Stripe (card 10.7)

The client's own Stripe account (not the platform's billing account). After step 1 the app calls
`POST /v1/payments/stripe/initialize {session_id}`: the server creates one PaymentIntent per session with the client's
secret key (amount in Stripe's minor units from the session, `Idempotency-Key` per session, metadata `tenant_id`,
`session_id`, `platform`), records a pending payment and answers `client_secret`, `publishable_key` and the wallets
(Apple Pay, Google Pay) for Stripe's payment sheet. A repeat call answers the same PaymentIntent. When the sheet
completes the app calls confirm (step 4), which verifies with Stripe: `succeeded` is captured, `requires_capture`
authorized, `canceled` failed, anything else pending (a declined attempt stays payable in the sheet). `record-payment`
takes only the PaymentIntent the server created. `POST /api/webhooks/stripe` (outside the tenant middleware; the client
from the PaymentIntent's metadata, `Stripe-Signature` checked with that client's webhook signing secret, 5 minute
tolerance) settles `payment_intent.succeeded` (amount checked), keeps `payment_intent.payment_failed` as the last decline
and fails on `payment_intent.canceled`. Once the session has expired, the reconciler (or a late confirm) cancels a
PaymentIntent that is still unpaid, so it can no longer be paid without an order. Contract: `contracts/payments/v1`.

### PayPal (card 10.8)

The client's own PayPal REST app (Orders v2). After step 1 the app calls
`POST /v1/payments/paypal/initialize {session_id, return_scheme?}`: the server gets an OAuth token (client credentials,
cached per client), creates the order (intent `CAPTURE`, the session total, `PayPal-Request-Id` per session, `custom_id`
`yc:<tenant id>:<session uuid>`, `invoice_id` `yc-<session uuid>`), records a pending payment and answers
`approval_url`, `return_url` and `cancel_url`. A repeat call answers the same order.

Return path: `return_url` / `cancel_url` are YottoCode pages (`/payments/paypal/success|cancel`). The app opens
`approval_url` in a secure in-app browser session (ASWebAuthenticationSession / Custom Tabs, as store sign-in) and
passes its own URL scheme as `return_scheme`: the return page then redirects to `<scheme>://payments/paypal/<outcome>`,
which closes the session (only an app scheme, never http/https or a system scheme; nothing from PayPal's query string
is passed on). Without `return_scheme` the pages just show a neutral message and the app matches them by prefix. With a scheme the URLs are signed
(`URL::signedRoute`, PayPal's `token` and `PayerID` outside the signature): an unsigned or altered `?app=` only gets the
neutral page.

Changing method (`OpenPayments`): an open payment on a session blocks another method. Just before another method's PSP
call, once its own checks (gateway set up, shown in the country, session payable) have passed (Tabby, Tamara, Stripe and
Tap initialize, Tap hash, APS sdk-token, wallet-pay), an open PayPal order is read from PayPal: not approved (`CREATED`,
`SAVED`, `PAYER_ACTION_REQUIRED`) → the PayPal payment is failed ("Abandoned") and never captured afterwards; approved →
captured and settled (on a session closed meanwhile as `paid_after_close`), so the new method is refused as already paid;
PayPal unreachable or its order lock busy → left open (still blocks). Tap hash and APS sdk-token, which allow
several attempts of their own, answer 409 "Another payment is already on this session" while a PayPal order is still
open (APS's own earlier sdk-token rows don't block); so do Tabby and Tap initialize. Stripe and Tamara give the order up
before taking their own creation lock (once their own checks would pass), so a slow PayPal call never outlasts that
lock; the PayPal order lock lasts 300 s, above its worst case (token and read each retried after a 401, then the
capture). record-payment only gives up an unapproved order and never captures (the
other PSP has usually charged already; PayPal's webhook captures an approved order and staff get the "paid twice"
alert). Giving up and capturing run under one lock per session (`checkout:paypal-order:{tenant}:{session}`), and a
capture re-reads the payment under it, so an order given up is never captured. A session in `payment_initiated` whose
payments are all closed can start any method, PayPal included: a new PayPal order then gets a new `PayPal-Request-Id`
(`yottocode-checkout-<uuid>-<attempt>`), so PayPal does not answer with the given-up order. wallet-pay on a session
paid another way answers `session_not_payable`. A 401 from PayPal's API drops the cached token and asks once more; a
second 401 is a credentials problem (staff alert).

Nothing is charged until the server captures. Confirm / record-payment / the reconciler read the order: `APPROVED` is
captured (`PayPal-Request-Id` per order; `ORDER_ALREADY_CAPTURED` is read again) only while the session still takes
payment and the order total is the session's (as Tamara's authorise, card 3.16; otherwise it is not taken and staff
are alerted); the capture's status and amount decide (`COMPLETED` captured, `PENDING` pending, `DECLINED`/`FAILED` or a
declined funding source failed). An order not approved by the time the session expires is failed (the reconciler
expires the session). `record-payment` takes only the order the server created. `POST /api/webhooks/paypal` (outside
the tenant middleware; the client from `custom_id`; PayPal's `verify-webhook-signature` with that client's webhook id,
fail closed, 503 when PayPal can't be asked) handles `CHECKOUT.ORDER.APPROVED` (captures an order the app never came
back for), `PAYMENT.CAPTURE.COMPLETED` and `PAYMENT.CAPTURE.DENIED` by reading the order the same way. Amounts: the
currency's decimals, none for HUF, JPY and TWD (with decimals: `psp_error`). Contract: `contracts/payments/v1`.

---

## TODO Items

- [x] Implement `/v1/checkout/record-payment` endpoint
- [x] Add Tap/APS verification (`PaymentVerifier`)
- [ ] Add cart clearing after order creation in `confirm()`
- [ ] Add Google Pay support

---

## Related Files

- `app/Http/Controllers/Api/CheckoutSessionController.php`
- `app/Services/Checkout/CheckoutSessionService.php`
- `app/Services/Checkout/PaymentVerifier.php` (PSP status check shared by record-payment, confirm and reconciliation)
- `app/Services/Checkout/CheckoutReconciler.php` (`checkout:expire-sessions`)
- `app/Models/CheckoutSession.php`
- `app/Models/PaymentTransaction.php`

---

## Notes

- **Idempotency:** Both session creation and confirm are idempotent
- **Fallback:** If Shopify order creation fails, it's queued for retry via `CreateShopifyOrderJob`
- **Session expiry:** Sessions expire after 30 minutes
- **Reconciliation (card 3.6):** every 5 minutes `checkout:expire-sessions` asks the PSP about every open payment of each `payment_initiated` session past `expires_at` before expiring it (an earlier attempt may be the charged one). Paid → the order is placed as confirm would (one order per session, safe alongside a concurrent confirm). Declined or unknown to the PSP → expired. PSP still pending, PSP unreachable, APS system error, credentials rejected or an unknown status → kept open and asked again; after 12 runs the session is flagged (`needs_review_at`) and staff get an admin-panel notification. `authorized`/`captured` sessions past expiry that nobody confirmed get their order too. A payment the PSP reports paid after the session expired or failed (confirm, record-payment, any webhook/callback, the reconciler) reopens the session, places the order and alerts staff (`review_reason` `paid_after_close`) (Tamara is the exception: its payment is only taken once we authorise it, so it isn't, card 3.16). A failed payment only fails the session if it is the latest one and no other payment on the session is paid. A session flagged while its payment was open (`psp_unreachable`, `psp_answer_unclear`, `psp_still_pending`) that is later reported paid has its flag lifted (`paid_after_flag`), gets its order (straight away from a webhook/callback, else via confirm or the next run) and staff are told not to create it by hand. A paid session whose store order fails after all retries is failed as `order_failed` and handed to staff; a later paid report only alerts and never places an order. Confirm on such a session answers `409 order_with_store`. An order that exists but could not be marked paid after all retries is flagged `mark_paid_failed` (status unchanged) and staff are alerted. Each payment is verified with its own PSP (a session can hold Tabby and Tap payments).
- **Paid amount check (card 3.12):** `verifyPayment()` of Tabby, Tamara, Tap and APS returns `PspPaymentStatus {status, amount, currency}` (amount as a decimal string with the currency's decimals; APS reports minor units, the others decimals). Confirm, record-payment, the reconciler, the Tabby/Tamara webhooks, the Tap callback and wallet-pay (charge answer, earlier-attempt lookup, 3-D Secure recheck) compare it with the session total at the currency's exponent. A mismatch flags the session `amount_mismatch` (`needs_review_at`, status unchanged), alerts staff and never places the order (the order lock re-checks the flag; a flagged session is never reopened or handed over as `order_failed`); confirm answers `409 payment_review`.
  - **Fails closed:** a status call (confirm, record-payment, the reconciler, Tap verify, wallet recheck) that reports the payment paid with no amount, or a zero one, is *not verified*: nothing is recorded, confirm answers `409 payment_pending` (retry), and the reconciler asks again on each run and at the cap flags `psp_answer_unclear` with a staff alert. No order is ever placed on a paid status alone. Signed callbacks (Tabby webhook body, Tap hashstring) use their signed amount; one without an amount is let through and logged at warning.
  - **Tamara:** the notification has no amount, so the webhook reads the order from Tamara; if Tamara can't be asked or gives no amount, nothing changes and the webhook answers 503 so Tamara retries.
  - **Tamara authorise (card 3.13):** an order Tamara reports `approved` (shopper finished the Tamara checkout) is not paid yet: the server calls `POST /orders/{id}/authorise` (idempotent at Tamara) and counts it paid only on an `authorised` answer (`fully_captured` with auto-capture). This happens wherever the status is read (confirm, the webhook, the reconciler), so once per order: afterwards Tamara reports `authorised` and authorise isn't called again. Tamara unreachable -> confirm 503 / webhook 503 / reconciler retries. Refused or another status -> not paid: confirm 409 `payment_pending`, webhook 503, the reconciler retries and flags `psp_answer_unclear` at the cap. An approved order whose total isn't the checkout total is never authorised; it is flagged `amount_mismatch` as above.
  - **Tamara authorise only while payable (card 3.16):** the server authorises an approved order only while its session still takes payments (`pending`, `payment_initiated`, `awaiting_confirmation`, not flagged `amount_mismatch`; `CheckoutSession::acceptsPayment()`), re-read just before the call. Otherwise (the session has an order, is `authorized`/`captured` by another payment, or is `expired`/`failed`) the order is left unauthorised, so the shopper isn't charged and the approval lapses: the Tamara payment is failed (`failure_reason` "Not taken: ..."), staff are alerted once, and a closed session (`order_created`, `expired`, `failed`) with no review flag yet is flagged `payment_not_taken`. An `authorized`/`captured` session is not flagged, so its order is still placed. A session already flagged `amount_mismatch` gets no second alert. Confirm on such a session answers `402` with `psp_status: failed`; the webhook answers 200 and later notifications for the failed payment are ignored. A Tamara payment already recorded authorised is authorised again without a fuss (idempotent; Tamara's order read can lag). If another payment of the session is recorded paid while Tamara authorises, staff get a "Checkout paid twice" alert to release one.
  - **APS:** the CHECK_STATUS answer must carry one of the merchant references the server issued for the session (sdk-token, wallet attempt; never an id the app recorded, card 3.13) and, when asked by fort id, the same `fort_id`; otherwise it is not verified. The amount is read from `authorized_amount` / `captured_amount` (`AmazonPaymentService::CHECK_STATUS_AMOUNT_FIELDS`) in the session currency's exponent. **These fields are not yet confirmed in the APS sandbox: until they are, an APS payment whose CHECK_STATUS has no such amount (or no `merchant_reference`) is flagged `psp_answer_unclear` for staff instead of getting its order automatically.**
  - A `mark_paid_failed` flag is cleared once the session reaches `order_created`.
- **APS SDK flow:** `/v1/payments/aps/sdk-token` records a pending payment and returns a server `merchant_reference` (`yc_…`, new per call) for the app to pass to the SDK; an app-chosen reference is no longer accepted (ignored, card 3.13). There is no APS callback: `POST /v1/payments/aps/callback` was removed in card 3.16 (404). Only the removed hosted page, `aps/initialize` and Apple Pay flows sent APS a `return_url` pointing at it; the SDK flow sends none (SDK_TOKEN has no return URL and the app's `FortRequest` has no such field), so the result reaches the server through confirm, record-payment or the reconciler (CHECK_STATUS).
- **One payment, one checkout (card 3.13):** `payment_transactions` is unique on `(tenant_id, psp_type, psp_transaction_id)`, and record-payment answers `409 payment_already_used` for an id already on another session of the client (the APS short and long psp_type names count as one). APS wallet attempts are checked with the Apple Pay access code and phrase when the gateway has them. APS payments without a numeric fort id are checked by merchant reference; APS "order not found" (036) counts as not paid.
- **Refunds (card 3.14):** not part of the mobile API; `POST /v1/payments/tap/refund` was removed (404). `TapService::createRefund()` (charge's currency and decimals) stays for a future staff-only portal action.
- **Staff alerts:** a PSP rejecting a client's credentials (HTTP 401/403, APS signature/merchant/access-code errors) notifies staff (super_admin, admin panel bell) once per gateway every 6 hours. A captured payment on a closed session and an order that failed after all retries also alert staff.
- **APS system errors** (response message codes 006, 071, 777–781, 784) are temporary: confirm answers 503 `psp_unavailable`, the reconciler asks again.
