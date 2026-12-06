# Shopify compliance webhooks and webhook setup

Card 3.14. Shopify requires every app in the App Store (and recommends every custom app) to handle three privacy webhooks. YottoCode also subscribes each connected store to the order and checkout webhooks it handles.

## What Ali sets up in the Partner dashboard

Compliance topics **can't** be subscribed through the Admin API. They're set once per app:

- **Partner dashboard** → Apps → the YottoCode app → Configuration → *Compliance webhooks*, or
- **`shopify.app.toml`**, if the app is managed with the Shopify CLI:

```toml
[webhooks]
api_version = "2025-10"

[[webhooks.subscriptions]]
compliance_topics = ["customers/data_request"]
uri = "https://portal.yottocode.com/api/webhooks/shopify/customers/data_request"

[[webhooks.subscriptions]]
compliance_topics = ["customers/redact"]
uri = "https://portal.yottocode.com/api/webhooks/shopify/customers/redact"

[[webhooks.subscriptions]]
compliance_topics = ["shop/redact"]
uri = "https://portal.yottocode.com/api/webhooks/shopify/shop/redact"
```

Use the production host (`APP_URL`). Shopify signs them with the app's client secret (`SHOPIFY_APP_CLIENT_SECRET`), like every other webhook.

A client on its **own custom app** needs the same three URLs in that app's configuration, and staff must put the custom app's client secret on the client (Clients → edit → *Shopify App Client Secret*), or its webhooks are rejected with 401. Once a client has its own secret, webhooks signed with the platform secret no longer apply to it. Connecting the client through the onboarding OAuth flow (the platform app) clears its custom app client id and secret (card 3.16), so the platform-signed webhooks apply to it again.

## Compliance webhooks

| Topic | Route | What happens |
|---|---|---|
| `customers/data_request` | `POST /api/webhooks/shopify/customers/data_request` | Collects everything YottoCode holds about the customer into an encrypted export and alerts staff in the admin panel. Staff download it from **System → Privacy requests** and give it to the client (Shopify expects it within 30 days). Nobody is emailed. |
| `customers/redact` | `POST /api/webhooks/shopify/customers/redact` | Deletes or empties that customer's data (table below). |
| `shop/redact` | `POST /api/webhooks/shopify/shop/redact` | Sent 48 hours after a store removes the app. Deletes or empties every shopper's data for the client; the client account is kept. |

Every request is checked by `VerifyShopifyWebhook` (HMAC of the raw body, 401 before anything is read). The client comes from `X-Shopify-Shop-Domain`, including suspended clients. Each delivery is stored as a `shopper_data_requests` row per client on that shop (one row per `X-Shopify-Webhook-Id`, so Shopify's retries aren't handled twice) and processed by the queued `ProcessShopperDataRequest` job; the webhook gets its 200 at once. A shop with no client gets a 200 and nothing is stored.

Who the request is about (`subject`) is stored encrypted and cleared when the job finishes. Logs carry ids, types and row counts only, never emails, phones or customer ids. A job that fails three times is marked `failed`, keeps its subject and raises a staff alert; staff retry it from Privacy requests.

### Customer data we hold

The customer is matched by the store customer id (GID and bare number), by email (case-insensitive) and phone, and by the order ids in the payload.

| Table | Personal data | `customers/redact` | `shop/redact` |
|---|---|---|---|
| `known_customers` | email, name | deleted | all deleted |
| `customer_tokens` | sign-in sessions | deleted | all deleted |
| `customer_wishlist_items` | wishlist | deleted | all deleted |
| `device_tokens` | push token linked to the customer | linked devices deleted; anonymous devices kept | all deleted |
| `carts` | customer id, device id, cart | deleted | all deleted |
| `cart_events`, `checkout_events` | customer id, email, device id | customer id and email emptied, device id set to `erased`; the anonymous event is kept for analytics | all deleted |
| `checkout_sessions` | email, phone, shipping address, customer id | emptied; amount, currency, status, line items and the store order kept | all emptied the same way |
| `payment_transactions.psp_session_data` | PSP responses that can echo the buyer | only `merchant_reference`, `flow`, `wallet`, `wallet_reference`, `outcome_unknown` kept | same, for all |
| `push_sends.target_options` | the customer a one-customer push went to | emptied; the push record is kept | emptied for all one-customer pushes |
| `shopper_data_requests` | earlier exports for this customer | export and subject cleared | all exports and subjects cleared |

A guest checkout without an email carries the client's own fallback address (`customer_email_is_guest_fallback`), which isn't the shopper's and is never matched by email.

### What `shop/redact` keeps

The `tenants` row (name, app key, status, Shopify shop domain, Shopify tokens and client id/secret, theme, home and welcome content, time zone), its portal users, subscription and add-ons, payment gateways, card brands, app configuration, presets, `shopper_data_requests` rows (as a record that the erasure ran, without exports) and `shopify_orders_mapping`. Checkout sessions and payments stay as financial records with personal fields emptied (table above). Push sends (title, message, counts) stay. Nothing is deleted at Shopify's side; Shopify erases its own data.

### Not covered

- Application logs written before this card may hold emails (the `Shopify orderCreate` request/response logs had the shopper's email and Shopify's response; they now log ids only). Log rotation removes old lines; nothing here rewrites log files.
- Rows in `failed_jobs` for older jobs (e.g. `CreateShopifyOrderJob`) hold model ids only.

## Order and checkout webhooks

`RegisterStoreWebhooks` runs after the client connects or reconnects Shopify (the onboarding OAuth callback). It calls `CommerceProvider::registerWebhooks()`; for Shopify that subscribes, through the Admin GraphQL API, to:

| Topic | Callback |
|---|---|
| `CHECKOUTS_CREATE` | `{APP_URL}/api/webhooks/shopify/checkouts/create` |
| `CHECKOUTS_UPDATE` | `{APP_URL}/api/webhooks/shopify/checkouts/update` |
| `ORDERS_CREATE` | `{APP_URL}/api/webhooks/shopify/orders/create` |

It's idempotent: a subscription already at the URL is kept, one for the topic at another URL (an old host) is moved with `webhookSubscriptionUpdate`, otherwise one is created. Store errors are retried (3 tries) and then raise a staff alert; they never break the connect flow.

For clients connected before this card, or after `APP_URL` changes, run:

```bash
php artisan commerce:register-webhooks              # every connected client
php artisan commerce:register-webhooks --client=12  # one client
```

Scopes: `orders/create` and the `checkouts/*` topics need `read_orders`, which is in the default `SHOPIFY_APP_SCOPES`. Shopify requires HTTPS callback URLs, so registration fails on a local `http://` `APP_URL`.

## Per-client app secrets and the shop domain

The secret that signed a webhook decides which clients it applies to (every Shopify webhook route, not only compliance):

- a client with its own custom app secret (`tenants.shopify_client_secret`, stored encrypted) gets only webhooks signed with that secret;
- the platform app's secret (`SHOPIFY_APP_CLIENT_SECRET`) applies only to clients on the shop with no secret of their own;
- anything else is a 401.

So a client can't reach another client on the same shop domain by signing with its own secret. `shopify_shop_domain` is staff-only in the portal (clients see it read-only), no two active clients may share it (portal form rule; staff can still save a suspended duplicate to untangle data), and the onboarding OAuth callback refuses a shop another active client already uses.

## Repeated shop/redact

A signed shop/redact can arrive again with a new webhook id (a replay or a resend). It is skipped (status `skipped`, logged) when the client already has a completed shop/redact and hasn't reconnected its store since (`tenants.shopify_connected_at`, set by the OAuth callback, and for a custom-app client whenever its client secret or shop domain is saved with both filled, card 3.16; token refreshes don't change it). Without a connect time, a repeat within 30 days is skipped.
