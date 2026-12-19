# Contract changelog

API <-> mobile app JSON contract for YottoCode. Schemas are JSON Schema draft 2020-12 with `$id` under
`https://contracts.yottocode.com/` (maps to this folder). Fixtures are validated by
`tests/Feature/Contract/HomeV2ContractTest.php`, `HomeLayoutContractTest.php`, `WelcomeV1ContractTest.php`, `CustomerV1ContractTest.php`, `CatalogV1ContractTest.php`, `CatalogCountriesV1ContractTest.php`, `AppConfigV1ContractTest.php`, `CheckoutV1ContractTest.php`, `DevicesV1ContractTest.php`, `PaymentsV1ContractTest.php`, `LandingPagesV1ContractTest.php`, `PushV1ContractTest.php` and `InAppMessagesV1ContractTest.php`; the mobile copy lives in `test/fixtures/contract/` of the app.

## 2026-12-20 — payment_pending says who it waits for: waiting_for (card 10.8)

Additive, checkout stays v1. App side: M10.2 (sync first).

- New `checkout/v1/payment_pending.schema.json` for the 409 `payment_pending` answer of `POST /v1/checkout/confirm` and
  `POST /v1/payments/tap/verify/{charge_id}`: `{ok: false, error: "payment_pending", message, retry_after, waiting_for}`.
- `waiting_for` "shopper": the provider reports the shopper has not approved or completed the payment, so nothing can
  have been taken (PayPal order CREATED/SAVED/PAYER_ACTION_REQUIRED; Stripe requires_payment_method,
  requires_confirmation or requires_action; Tamara new; Tabby created/new). The app may let the shopper pay again or
  choose another method. "provider" in every other case (processing, PayPal capture PENDING, an unclear or unknown
  answer, Tap): money may have been taken, do not offer another payment. Missing or unknown: treat as "provider".
- Fixtures: `checkout-v1/payment_pending.shopper.json`, `checkout-v1/payment_pending.provider.json`.

## 2026-12-20 — PayPal QA: changing method after a PayPal cancel (card 10.8)

Wording only, payments stays v1. `payments/v1/paypal_order`: after a PayPal cancel the shopper can choose PayPal again
or another method. When another method starts (any initialize, Tap hash, APS sdk-token, wallet-pay), just before its
payment provider is called, a PayPal order PayPal reports not approved is given up; an approved one is captured instead
and the other method is refused as already paid (call confirm). record-payment only gives up an unapproved order. If
the other method then fails, PayPal can be chosen again: it creates a new order. `return_url` / `cancel_url` with a `return_scheme` are now signed URLs
(match them by prefix as before).

## 2026-12-20 — PayPal for shoppers: paypal_order (card 10.8)

Additive, payments stays v1. App side: M10.2 (sync first).

- New `POST /v1/payments/paypal/initialize` (`payments/v1/requests/paypal_order`): `{session_id, return_scheme?}`.
  `return_scheme` is the app's own URL scheme (lowercase, not http/https). The server creates one PayPal order per
  session (intent CAPTURE, the session total) with the client's PayPal app and answers `payments/v1/paypal_order`:
  `transaction_id`, `psp_type` "paypal", `order_id`, `approval_url`, `return_url`, `cancel_url`, `is_test_mode`.
- Open `approval_url` in a secure in-app browser session (as store sign-in). PayPal returns to `return_url` (approved)
  or `cancel_url`; with `return_scheme` these YottoCode pages go on to `<return_scheme>://payments/paypal/success` or
  `.../cancel`. Then call `POST /v1/checkout/confirm`: the server captures and checks amount and currency.
- `payments/v1/error`: the same codes for paypal/initialize; `psp_error` also covers a currency PayPal doesn't take and
  HUF/JPY/TWD amounts with decimals.
- Fixtures: `payments-v1/paypal_order.created.json`, `payments-v1/requests/paypal_order.json`,
  `payments-v1/requests/paypal_order.without-scheme.json`.

## 2026-12-20 — Stripe for shoppers: stripe_payment_intent (card 10.7)

Additive, payments stays v1. App side: M10.1 (sync first).

- New `POST /v1/payments/stripe/initialize` (`payments/v1/requests/stripe_payment_intent`): `{session_id}` only. The
  server creates one PaymentIntent per session with the client's own Stripe secret key (amount and currency from the
  session) and answers `payments/v1/stripe_payment_intent`: `transaction_id`, `psp_type` "stripe", `payment_intent_id`,
  `client_secret`, `publishable_key`, `is_test_mode`, `amount`, `currency`, `merchant_display_name` and `wallets`
  (`apple_pay {merchant_id}`, `google_pay {environment}` when the client offers them through Stripe; both run inside
  Stripe's payment sheet, not through `/v1/checkout/wallet-pay`). A repeat call answers the same PaymentIntent.
- When the sheet completes, call `POST /v1/checkout/confirm` as for other providers; it verifies with Stripe (status,
  amount, currency). A decline keeps the PaymentIntent payable: show the sheet again with the same answer.
- `payments/v1/error`: the same codes for stripe/initialize; `psp_error` also covers an amount Stripe can't take
  (three-decimal currencies only in whole tens of fils).
- Fixtures: `payments-v1/stripe_payment_intent.created.json`, `payments-v1/stripe_payment_intent.no-wallets.json`,
  `payments-v1/requests/stripe_payment_intent.json`.

## 2026-12-19 — payment providers per country: provider_not_available_in_country (card 9.5)

Additive, checkout and payments stay v1. App side: M9.5 (sync first).

- Each provider has "Show in" (portal): all countries, only some, or all except some, picked from the client's
  countries. `GET /v1/payment-settings` lists in `payment_methods` and `supported_digital_wallets` only the providers
  shown in the shopper's country (X-Country or `country`, resolved as before). Shape unchanged; the app re-reads it
  when the shopper changes country.
- A provider's currencies (card 9.1) no longer hide it or refuse a payment; they only warn in the portal. PayPal now
  shows for AED and SAR when the client shows it there.
- New 422 `provider_not_available_in_country` with `country` (ISO 3166-1 alpha-2):
  - `POST /v1/checkout/session` (`checkout/v1/session_error`, with `currency` as before): the client has providers but
    shows none in the shopper's country. The session keeps that country (X-Country, else
    `shipping_address.country_code`).
  - `POST /v1/checkout/wallet-pay` (`checkout/v1/error`) and `POST /v1/payments/tamara/initialize` (`payments/v1/error`):
    the chosen provider isn't shown in the session's country; nothing is sent to the provider. (Tabby initialize, which
    has no contract, answers the same.)
  - The three schemas list the code and allow `country` with it only.
- `currency_not_supported`: still answered by `POST /v1/checkout/session`, now only when none of the client's countries
  pays in the currency. On wallet-pay and Tamara initialize it is deprecated and no longer answered, but stays in both
  enums (additive rule) so an older answer is still valid.
- Fixtures: `checkout-v1/session_error.provider-not-available-in-country.json`,
  `checkout-v1/error.provider-not-available-in-country.json`, `payments-v1/error.provider-not-available-in-country.json`;
  `checkout-v1/session_error.currency-not-supported.json` now shows EUR (a currency none of the client's countries pays
  in), same shape.

## 2026-12-19 — pictures per language: image_by_language (card 9.4)

Additive, every version unchanged (sections v1, home v2, landing-pages v1, welcome v1, in-app-messages v1). App side: M9.4
(sync first). Without it nothing changes: the app shows `image` as before.

- New `sections/v1/common.schema.json#/$defs/image_by_language`: an optional object next to an `image`, language code →
  image (`{url, ratio}`, the same ratio as the image beside it), at least one entry, never the client's default language.
  The app shows the picture for the shopper's language (the language it picks text in), else `image`.
- Where: hero slides, `promo_banner` props, `banner_pair` items, `banner_grid` row items, `tile_rail` items; the landing
  page `banner` (ratio `banner`); welcome screens (single_hero, carousel slides, benefits); in-app messages (same ratio as
  the type's `image`, only when the message has an `image`). Absent when the client set none; a picture whose file is
  gone is left out (and the key with it when none is left).
- Fixtures: `home-v2/pictures-by-language-fashion.json` (hero, banner_pair, promo_banner),
  `home-v2/pictures-by-language-grocery.json` (hero, tile_rail, promo_banner, banner_grid),
  `landing-pages-v1/landing_page.winter-edit.json`, `welcome-v1/pictures-by-language.json`,
  `in-app-messages-v1/messages.pictures-by-language.json`.
- Push texts (portal) can now be written per language; nothing changes in the push payload: each phone gets the title
  and message in its registered `language`, else the client's default language.

## 2026-12-19 — devices v1: the device's country; content follows X-Country (card 9.3)

Additive, devices stays v1. App side: M9.3.

- `POST /v1/device-tokens/register` takes an optional `country` (ISO 3166-1 alpha-2, the app's X-Country), for pushes
  "By country". Leaving it out keeps the last one; a device without one, or with a country the client doesn't offer,
  counts as the client's default country. Fixture `devices-v1/requests/register.json` sends it.
- Clients can limit Home and landing page sections, landing pages, welcome screens and in-app messages to some of
  their countries. The server filters: `/v1/home`, `/v1/landing-pages/{handle}` (and its products), `/v1/welcome` and
  `/v1/in-app-messages` read X-Country (or `country`) as `/v1/home` does and serve only what is for that country. A
  landing page for other countries is the usual 404 `not_found`; welcome screens for other countries are the
  not-set-up answer (`enabled: false`). No field is added to those responses (the targeting stays on the server), so
  their schemas and fixtures are unchanged. The app sends X-Country on these four calls and reloads them when the
  shopper changes country.

## 2026-12-19 — catalog v1 countries: a store selling to no country (card 9.1 QA)

`GET /v1/catalog/countries` no longer answers 503 when the store answered but its markets name no country (and none
were read before): it answers `countries: []` and `default_country: null`; the app then sends no X-Country and the
store's own defaults apply. 503 stays for a store that isn't connected or can't be reached. Schema: `countries` may be
empty, `default_country` is null exactly when it is. Fixture `countries.none.json`.

## 2026-12-19 — checkout v1 / payments v1: currency_not_supported before a charge (card 9.1 QA)

Additive. `POST /v1/checkout/wallet-pay` and `POST /v1/payments/tamara/initialize` answer 422 `currency_not_supported`
with `currency` (the session_error shape) when the chosen provider doesn't take the session currency; nothing is sent
to the provider. Both `error.schema.json` files list the code and allow `currency` with it only. Fixtures
`checkout-v1/error.currency-not-supported.json`, `payments-v1/error.currency-not-supported.json`.

## 2026-12-19 — catalog v1 countries, checkout v1 session_error, payment-settings follow the currency (card 9.1)

Additive, catalog and checkout stay v1. App side: M9.1 (sync first). The app's hard-coded countries go.

- New `GET /v1/catalog/countries` → `catalog/v1/countries.schema.json`: `default_country` and `countries[]` with `code`
  (ISO 3166-1 alpha-2), `name` (in the shopper's language from Accept-Language, else the client's default language),
  `flag` (emoji), `currency {code, symbol}` and `phone_code` (`+971`, null for a territory without one). The store's
  countries (Shopify Markets) that the client offers (portal: Store details > Countries), store order, never empty;
  503 when none is stored yet and the store can't be reached. Fixtures `countries.ae-sa.json`,
  `countries.ae-sa-arabic.json`, `countries.picked.json`, tested by `CatalogCountriesV1ContractTest`.
- `X-Country` / `?country=` everywhere: once the client has countries, a country not in that list, or none, is
  `default_country` (prices, currency, payment methods). A value that isn't a country code is still a 422 except on
  the lenient routes (`/v1/home`, landing pages, now also `/v1/payment-settings`), where it is the default country too.
- `GET /v1/payment-settings` reads the country: `currency_code` is that country's currency and `payment_methods` only
  lists providers that take it (each provider's currencies are in `PaymentGatewayType::supportedCurrencies()`; e.g.
  Tabby is hidden for USD).
- `POST /v1/checkout/session`: new 422 `currency_not_supported` with `currency` when none of the client's countries pays
  in it or none of its payment providers takes it. Its 422 refusals (`minimum_order_not_met` too, unchanged) are now
  described by `checkout/v1/session_error.schema.json`; fixtures `session_error.currency-not-supported.json`,
  `session_error.minimum-order-not-met.json`.

## 2026-12-19 — push v1: a landing page shoppers can't open (card 8.16)

Wording only, push stays v1 (in-app-messages v1 links use the same `push_link`). A `landing_page` link to a page
shoppers can't open (ended, not started, unpublished or unknown) no longer "opens Home": the app opens the landing page
screen, which shows its "page unavailable" state with Back to Home. Unknown link types and values still open Home.

## 2026-12-19 — customer v1: session `created` (card 8.12 follow-up)

Additive, customer stays v1. App side: M8.3 (analytics sign_up vs login).

- `session`: new required `created` (boolean): true when this sign-in created the shopper's account (signup; social-login
  that created the customer; store-login whose Shopify account was created during this sign-in), false for a login of
  an existing account and always on renew. Fixtures: `session.login.json` false, `session.signup-minimal.json`,
  `session.store-login.json` and `session.social-apple.json` true.
- Apple on Android: the app sends `state` as `<services_id>:<random>`; the return URL hands a cancel or error
  (`error`, `state`, no ID token) back to the app too, to the client's Android package from Sign-in options (no longer
  the Firebase file). A return no app can be found for gets a short HTML page, not JSON.

## 2026-12-19 — customer v1: Google and Apple sign-in on classic stores (card 8.12)

Additive, customer stays v1. App side: card M8.3.

- New `POST /v1/customer/social-login` (`requests/social_login.schema.json`: `provider` `google` | `apple`,
  `id_token`, `nonce` (required for apple: the raw nonce, Apple got its SHA-256), optional `first_name`/`last_name`
  (Apple gives the name the first time only)) → `session` with `sign_in` `google` or `apple`. Only for a provider
  `sign-in-options` lists in `social`; never on a store with its own sign-in page (409 `sign_in_not_offered`).
- The server checks the ID token against the provider's keys, issuer, this app as audience (Google: the client's iOS,
  Android or web client id; Apple: the app's bundle id or the Services ID), expiry and nonce, then signs the shopper
  in as the store customer with that verified email (case-insensitive), created when there is none. An Apple private
  relay address is its own customer. New error `403 email_unverified`; refused tokens are `401 invalid_credentials`.
- `POST /v1/customer/social-login/apple/callback` is Apple's return URL for Sign in with Apple on Android (form post
  from Apple, not called by the app): it redirects to the client's Android app as
  `intent://callback?…#Intent;package=<package>;scheme=signinwithapple;end` (the `sign_in_with_apple` plugin's
  convention); the app then calls social-login.
- Fixtures: `requests/social_login.google.json`, `requests/social_login.apple-first-time.json`,
  `session.social-apple.json`, `error.email-unverified.json`.
- QA: `nonce` is required on social-login for Google too and on store-login, and always checked against the ID token.
- QA: new error `409 account_exists_sign_in_with_password` when an account with a password has the email (never
  taken over by Google or Apple, verified or not; the app offers email and password sign-in). Fixture
  `error.account-exists.json`.

## 2026-12-19 — customer v1: the store's own sign-in, `sign_in` (card 8.12)

Additive, so customer stays v1 (the product is not launched). App side: card M8.3 (sync first).

- New `GET /v1/customer/sign-in-options` → `customer/v1/sign_in_options.schema.json`: `method` `store` (the store has
  its own sign-in page: Shopify's new customer accounts), `password` (email and password, plus our Google and Apple
  buttons in `social` when on) or `none` (sign-in not set up yet). `store` holds `authorization_endpoint`, `client_id`,
  `redirect_uri` (the app's `shop.<id>.yottocode://callback` scheme) and `scope` for an OAuth 2.0 code flow with PKCE
  (S256) in a secure browser sheet; the schema description lists the parameters the app adds.
- New `POST /v1/customer/store-login` (`requests/store_login.schema.json`: `code`, `code_verifier`, `redirect_uri`,
  optional `nonce`) → the usual `session`. The server swaps the code for the store's tokens and keeps them; renew
  (refresh) and logout (ends the store's session) are unchanged for the app. The session lasts 30 days; the server
  refreshes the store's hour-long access token when it expires (QA) and puts the new one on the cart. 401 `invalid_credentials` when the store
  refuses the code.
- `session`: new required `sign_in` (`password` | `store` | `google` | `apple`), kept on renewal. Only password sessions
  can change the email or password (others get 422 with reason `not_supported`) and need `current_password` to delete
  the account: `requests/account_delete` no longer requires it.
- New error `409 sign_in_not_offered`: email login, sign-up and password reset on a store with its own sign-in page,
  or store-login on a store without one.
- Fixtures: `sign_in_options.{store,password,password-social,none}.json`, `session.store-login.json`,
  `requests/store_login.json`, `requests/account_delete.no-password.json`, `error.sign-in-not-offered.json`;
  `session.login.json` and `session.signup-minimal.json` gain `"sign_in": "password"`.
- Server only: profile, addresses and orders of store sessions are read through the store's Admin API by customer id;
  carts carry the signed-in shopper as `buyerIdentity` (also a cart started before signing in).

## 2026-12-19 — in-app messages v1 (new, card 8.10)

New endpoint `GET /v1/in-app-messages` and schema `in-app-messages/v1/in_app_messages.schema.json`. App side: card M8.6
(sync first); no existing shape changes.

- Response `{version: 1, messages: [...]}`, newest first, only the messages this shopper should see now: turned on,
  inside `starts_at`/`ends_at`, and for their audience (the server decides: `X-Customer-Token` valid = signed in, an
  invalid one counts as a guest; `Accept-Language` matched to the client's languages, else their default).
- Message: `id` (integer), `type` (`top_banner` | `popup` | `bottom_sheet` | `full_screen`), `title` (localized_text),
  `message`, `image` (`{url, ratio}`; ratio `square` 1:1, `landscape` 4:3, `wide` 16:9, `portrait` 9:16 by type,
  required for `full_screen`), `button_label` (always null for `top_banner`), `link` (a push link from
  `push/v1/push_link.schema.json`, as an object; null = the button only closes), `frequency` (`once` per install |
  `every_open`), `starts_at`, `ends_at` (UTC or null).
- How each type is drawn with the client's theme is written in the schema description (the portal preview draws the
  same). Fixtures: `fixtures/in-app-messages-v1/messages.json` (one of three types) and `empty.json`, checked against
  the API in `tests/Feature/Contract/InAppMessagesV1ContractTest.php`.

## 2026-12-19 — app-config v1: `analytics {enabled}` (card 8.11)

Additive, so `/v1/app-config` stays v1 (the product is not launched). The app reads it in card M8.2 after the next sync.

- `app-config/v1/app-config.schema.json`: new required `config.analytics` `{enabled: boolean}` (no other keys), always
  sent, last in `config`. `true`: the app logs the GA4 e-commerce events of `documentation/card-notes/8.11.md` through
  Firebase Analytics; `false`: it logs nothing and keeps analytics collection off. True once the client's Firebase project
  is connected (staff saved the server key and both app files), unless the client switched analytics off (portal:
  Settings > Analytics; on by default). The GA4 property id the client enters stays in the portal; a stored `analytics` group is never passed through.
- Build export: `php artisan client:app-assets <client> <folder>` also writes `<folder>/analytics.json`, the same
  `{"enabled": bool}` object, so a build knows whether to include Firebase Analytics. Removed with the other export files
  when an export fails. `app-assets.json` is unchanged (the app's build tool rejects unknown keys there).
- Fixtures: `app-config-v1/default.json` gains `"analytics": {"enabled": false}`; `branded-grocery.json`
  `"analytics": {"enabled": true}` (its client has Firebase connected and analytics on).

## 2026-12-19 — push v1 (new) and devices v1 `language` (card 8.10)

New contract for portal pushes; additive change to device registration. App side: card M8.6 (sync first).

- New `push/v1/push_link.schema.json`: where a push opens when tapped. A section link (`sections/v1` common `link`,
  same types and values) or the new app-only `{"type": "screen", "value": "home" | "basket" | "wishlist" | "orders"}`
  (the app's `AppScreen`). The portal's "When tapped, open" offers product, collection, category, landing page, app
  screen and web page (`url`). `screen` is not a section link type: `sections/v1` is unchanged.
- New `push/v1/push_data.schema.json`: the FCM `data` of a portal push. All values are strings (FCM); `link` is the JSON
  text of a push link, as before (card 3.21) but now for every type. A push without `link` only opens the app. Staff may
  add other string keys (the portal's staff-only Advanced field); the app ignores keys it doesn't know.
- Fixtures `fixtures/push-v1/`: `link.<type>.json` for each type the portal offers and `data.*.json` (no link, screen,
  url, a staff extra key). Validated by `tests/Feature/Contract/PushV1ContractTest.php`; the portal's payload per type
  is checked against the same schemas in `tests/Feature/Push/PushNotificationsPageTest.php`.
- `devices/v1/requests/register.schema.json`: optional `language` (a `language_code`): the language the app shows the
  shopper. Send it on every registration and register again when the shopper changes language; leaving it out keeps
  the last one. Used for pushes sent "By language"; a device that never sent one counts as the client's default
  language. The request fixture gains `"language": "en"`; responses are unchanged. Invalid codes are 422.
- Server only, no shape change: each portal push carries `fcm_options.analytics_label` = `yc-push-<send id>` so its
  deliveries (Android) and opens can be found in the client's Firebase Messaging reports.

## 2026-12-19 — home v2.1: when `home_layout` changes (card 8.8)

No shape change: no new field, values and fixtures unchanged. Only which value is served while a switch waits:

- A layout switch made in the portal (Home screen editor or Store details) is a draft. `/v1/home` keeps serving the
  layout shoppers had, and the same sections, until the client publishes the new layout; it is published only when it
  has content: `single` once the Home is published, `per_category` once every top-level category has a published tab.
  So the app never gets `per_category` for tabs that have nothing published, and never loses its tabs before the Home
  that replaces them is published.
- Without a switch waiting, the value is as before: the client's choice, else their industry's default. The sign-up
  step's answer applies straight away (no shopper has the app yet).
- Kept on the server as `tenants.published_home_layout_mode` (null when nothing waits); see
  `App\Services\Home\HomeLayoutSwitch`. `home/v2/home.schema.json` description updated.

## 2026-12-19 — home v2.1: `home_layout`, one Home or a Home per top-level category (card 8.7)

Added in place, so `/v1/home` stays v2 (the product is not launched; no app build reads v2 without it). The app reads it
in card M8.1 after the next sync.

- `home/v2/home.schema.json`: new required top-level `home_layout`, `"single"` | `"per_category"`, between `version`
  and `theme`. `single`: one Home screen for everyone; the app shows no tab bar and loads `/v1/home` without
  `?category`. `per_category`: one Home screen per top-level category; the app shows tabs at the top, one per top-level
  category in the client's order, and loads each with `?category=<handle>` (unchanged). The value is the same in every
  response, whatever `?category` is.
- Served value: the client's choice (portal, card 8.7), else their industry's (theme's) default: Fashion
  `per_category`, Grocery `single`. Themes do not carry it in `theme` (themes stay v1, unchanged).
- Fixtures: every `home-v2` fixture gains `home_layout` with its theme's default: `grocery-default.json` is `single`;
  `fashion-default.json`, `french-client.json`, `arabic-only.json` and `unknown-section.json` are `per_category`.

## 2026-12-07 — theme v1 as a build file: `theme.json` from `client:app-assets` (card 6.9)

No schema change (themes stay v1, `/v1/home` stays v2). For client app builds (card M6.4), `php artisan client:app-assets
<client id or app key> <folder>` now also writes `<folder>/theme.json`: the client's theme exactly as `/v1/home` serves it
as `theme` (same code: `ThemeBranding::themeFor()`), so the app parses it with the same model. It validates against
`themes/v1/theme.schema.json` and has the same shape as `theme` in the `home-v2` fixtures (`fashion-default.json`,
`grocery-default.json`).

- Brand colours are applied as in `/v1/home` (and on-colours recomputed); `tokens` carries the staff Design system values
  (`spacing`, `section_gap`, `font_weights`, `color_roles`) as currently saved. Pretty-printed UTF-8 JSON, one object.
- No app-wide default: a client without a theme (and no default theme) is an export error, and like a missing icon or
  splash it removes `theme.json` (with `icon.png`, `splash.png`, `app-assets.json`) from an earlier export.
- `app-assets.json` is unchanged (no new keys); `icon.background` is still `tokens.colors.accent` of this theme.

## 2026-12-06 — theme v1.3: section gap, font weights and colour roles (card 6.5)

Additive, so themes stay v1 (and `/v1/home` stays v2). The staff Design system page edits these per theme; the server
always sends them (it fills each theme's defaults), so all three are required in `tokens`. Served by `/v1/home` since
the card 6.5 seeder and data migration (`2026_12_18_100000_add_design_system_tokens_to_themes`; themes other than
Fashion and Grocery get the Fashion values). The app gets them with the next sync.

- `themes/v1/theme.schema.json` `tokens.section_gap`: a `tokens.spacing` step name (`xs` | `sm` | `md` | `lg` | `xl`).
  The one gap between Home sections, also above the first section (below the header). The spacing scale itself stays
  `tokens.spacing` (unchanged; the same page edits it).
- `tokens.font_weights {heading, price, button}`: 100–900, multiples of 100. Heading = section and screen titles,
  price = the current price (cards, rails, product page), button = button text. They override the weight of the
  matching text styles; sizes and line heights stay in `typography.scale`.
- `tokens.color_roles {selected_tab, price, button}`: each names a brand colour key of `tokens.colors`
  (`primary` | `secondary` | `accent` | `text_primary`), never a hex value; the app reads the brand-merged colour
  from `tokens.colors`. selected_tab = selected tab, chip or bottom-nav item; price = current price (sale styling
  keeps `sale`); button = main button fill (text: `on_primary` / `on_secondary`, else black or white by contrast).
- Defaults (all `home-v2` fixtures): Fashion `section_gap` `md` (16), weights heading 600 / price 600 / button 500,
  roles selected_tab `accent`, price `accent`, button `primary`. Grocery `section_gap` `xl` (24), weights 800 / 800 /
  800, roles selected_tab `primary`, price `text_primary`, button `primary`.

## 2026-12-04 — landing pages v1: decisions applied, endpoints served (card 3.21)

Edited in place, same day as the v1 contract below and before any app sync, so the version stays 1. The contract test now
also stores each page fixture through the portal's publisher and checks that the API answers it exactly.

- `landing_page.schema.json`: `products.scope` is no longer served; `products` is `{filters}` only. The client's pick of
  categories and brands stays on the server, which applies it to `/products`. A category whose name the store can't give
  right now is left out of the chips (so a page can briefly have no category chips).
- `landing_page.schema.json`: `sections` allows at most 6 widgets and never `announcement_bar` or `hero` (the banner
  takes the hero's place); the home's theme rules still apply (types it doesn't allow are not served, like `/v1/home`).
- `landing_page.schema.json`: `banner.image.ratio` is always `banner` (the theme's existing wide banner ratio; no new
  ratio). `hero` was too tall on Fashion: it filled the first screen.
- `/products`: the app shows no sort control and sends no `sort` (the store's default order); `sort` stays optional.
- Unchanged and confirmed: one chip per dimension (`category`, `brand` single values); unknown, unpublished and
  out-of-dates pages are the same 404 `not_found` (message "This page is no longer available.").
- Fixtures: `products.scope` dropped from both page fixtures; `landing_page.back-to-school.json` banner ratio `hero` →
  `banner`.
- Push: a portal push can open a landing page. The push data then carries `link` = the JSON string
  `{"type":"landing_page","value":"<handle>"}` (the section link shape, as AppLink.fromPushData reads it; FCM data values
  are strings) next to any custom data; still no push schema here (roadmap B6).

## 2026-12-04 — landing pages v1, landing_page links, catalog product page written down (card 3.21)

New endpoints (contract only; the API comes with the rest of the card) and one additive link type. No existing shape
changes. Not synced to the app yet: once synced, the app's Dart link model must accept `landing_page` (the Fashion
home fixture uses it).

- New `landing-pages/v1/landing_page.schema.json`: `GET /v1/landing-pages/{handle}` answers
  `{ok, version: 1, handle, title, banner, sections, products, starts_at, ends_at}`.
  - `title`: localized_text. `banner`: `{image, title?, text?, cta?: {label, link}}` or null (image is the section
    `image` {url, ratio, alt?}; label/title/text are localized_text).
  - `sections`: widgets under the banner, any home section (same envelope and per-type schemas as `/v1/home` v2,
    already filtered and ordered; unknown types skipped). No theme in the response: the page uses the home's theme.
  - `products.scope {categories: [category collection ids], brands: [brand ids]}`: what the client picked (on Shopify a
    brand id is the vendor name); at least one list non-empty; with both, a product must match both. Informational,
    the app never sends it back.
  - `products.filters {categories: [{id, title: localized_text}], brands: [{id, name}]}`: the chips above the list; a
    row is shown only when non-empty; a chip only narrows within the scope.
  - `starts_at` / `ends_at`: ISO 8601 UTC or null. Outside them, and for an unknown or unpublished handle, the page
    and its products answer 404 `not_found`.
- New `landing-pages/v1/products.schema.json`: `GET /v1/landing-pages/{handle}/products?category=&brand=&sort=&first=&after=`
  answers exactly a catalog product page (below) with `facets: []`. `category` and `brand` are one chip id each
  (both = narrow by both); `sort`, `first`, `after` are those of `/v1/catalog/products` (paging is `after` =
  `page.end_cursor`, not `cursor`). Query documented as `landing-pages/v1/requests/products.schema.json`. A category or
  brand that isn't one of the page's chips is 422 `validation_failed` (`errors.category` / `errors.brand`).
- New `landing-pages/v1/error.schema.json`: the customer v1 error shape `{ok: false, error, message, errors?, retry_after?}`
  with codes `not_found`, `validation_failed`, `rate_limited`, `store_unavailable`. A bad X-App-Key keeps the
  middleware's existing 404, outside the contract.
- New `catalog/v1/product.schema.json` and `catalog/v1/product_page.schema.json`: the product card and product page that
  `/v1/catalog/products`, `/search`, `/product` and `/products/by-ids` already serve (OpenAPI CommerceProduct /
  CommerceProductPage), written down so the landing products can reuse them. No shape change; the contract test checks
  them against the real `/v1/catalog/products` and `/v1/catalog/product` output.
- `sections/v1/common.schema.json`: `link_type` gets `landing_page`; its `value` is a landing page handle
  (new `$defs/landing_page_handle`: `^[a-z0-9]+(-[a-z0-9]+)*$`, at most 64). Usable everywhere a link is (hero, promo
  banner, banner CTA, ...). Grids that restrict their link type (shop_by_category, shop_by_brand) are unchanged.
  Push notification links have no schema in `contracts/` yet (roadmap B6), so nothing changes there.
- Fixtures: new `fixtures/landing-pages-v1/` with `landing_page.back-to-school.json` (en + ar, categories and brands,
  banner with CTA, category/brand/promo widgets, dates), `landing_page.brands-sale.json` (brands only, no category
  chips, no widgets, no start date), `products.filtered.json` (category + brand applied, sorted by price, next cursor),
  `error.not-found.json`, `error.validation-filter.json`, and `requests/products.filtered.json` /
  `requests/products.next-page.json`. `home-v2/fashion-default.json` and `sections-v1/hero.json` get a third hero slide
  linking to `{type: landing_page, value: back-to-school}`.

## 2026-12-04 — devices v1: Firebase Cloud Messaging tokens (card 3.20)

Breaking change made in place (same version folder: the product has not launched, no released app build reads or sends
the old shape). The app moves in card M3.13; until then its OneSignal registrations are refused (422).

- `devices/v1/requests/register.schema.json`: `push_token` is the app install's FCM registration token
  (`FirebaseMessaging.getToken()`); register again on `onTokenRefresh`. `provider` is optional and only `"firebase"`
  (was `"onesignal" | "firebase"`, default `onesignal`); `"onesignal"` is now 422. No other field changed; there never
  was a separate OneSignal player/subscription id field.
- `devices/v1/register.schema.json` (201): `data.provider` is `const "firebase"` (was `"onesignal" | "firebase"`).
  Pushes go through each client's own Firebase project; a token FCM reports as `UNREGISTERED` (or `INVALID_ARGUMENT`
  about the token) is deleted on the next send, and the app registers again with its new token.
- Fixtures `devices-v1/requests/register.json`, `register.guest.json`, `register.customer.json`: an FCM-style token and
  `provider: "firebase"`.
- Push payload (not a schema): the notification's `title`/`body` are in FCM's `notification`; the client's custom data
  is in `data`, where FCM allows only string values, so object values arrive as JSON strings: `link` comes as
  `"{\"type\":\"product\",\"value\":\"123\"}"` (the app's `AppLink.fromPushData` already accepts a JSON string).
- Server side: OneSignal devices already stored are deleted by migration (OneSignal ids can't be sent to through FCM).

## 2026-11-28 — text in each client's languages; any store language (card 3.18)

Breaking shape change made in place (same version folders: the product has not launched, no app build reads the old
shape). The app moves in card M3.12.

- `localized_text` (`sections/v1/common.schema.json`, used by every section type and by `welcome/v1`) is now a map of
  language code to text instead of `{en, ar|null}`: `{"fr": "Nouveautés", "en": "New arrivals"}`, `{"ar": "..."}`.
  Keys are the client's languages (the codes in `GET /v1/catalog/languages`) and match the new
  `common.schema.json#/$defs/language_code` (`^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$`, e.g. `en`, `fr`, `pt-BR`); at least one
  key; values are non-empty strings. The client's default language is always present (the server enforces it); a
  language the client has not translated is left out, never `null`. The app shows the shopper's language, else the
  client's default language, else any value present. The app derives text direction from the code (ar, he, fa, ur are
  right-to-left).
- `GET /v1/catalog/languages` (`catalog/v1/languages.schema.json`) passes through every language the store publishes
  instead of only en/ar: `code` is any `language_code` (was `enum [en, ar]`), and the list has no maximum (was 2). It is
  still never empty (English only when the store reports none), `default_language` is the store's primary language and
  is in the list, and `name` is the language's own name. This is the app's one source for the client's languages;
  app-config gets no languages block.
- Fixtures: `"ar": null` entries dropped everywhere. New `home-v2/french-client.json` and `welcome-v1/french-client.json`
  (French default plus English, some texts French only), `home-v2/arabic-only.json` and `welcome-v1/arabic-only.json`,
  `catalog-v1/languages.fr-en.json` and `catalog-v1/languages.ar-only.json`; `catalog-v1/languages.ar-default.json` now
  lists all four store languages (ar, fr, en-GB, en).
- Correction (backend, same card): `GET /v1/catalog/languages` offers only the store languages the app supports (one
  server list, en and ar today; a regional variant such as en-GB counts as its language). The schema stays open
  (`code` is any `language_code`), so adding a language needs no contract change; the description says so. The list is
  stored on the client (read from the store on connect or on the first call; staff can edit it and the default), so it
  no longer depends on the shopper's country, and a 503 now only happens while nothing is stored and the store is down.
  The French fixtures stay valid: the contract test adds French to the server list for them.
- `app-config/v1`: `config.store.delivery_eta_text` is now defined: `localized_text` or null (it was sent as
  `{en, ar|null}` without a schema). `branded-grocery.json` shows it.
- Unchanged and still en/ar by design: `theme.tokens.typography.font_family` (per script, not per client language) and
  the Tamara checkout request `language` (Tamara accepts only en/ar).

## 2026-11-27 — APS callback removed (card 3.16)

No schema changes; it was never part of the contract and the app never called it.

- `POST /v1/payments/aps/callback` is removed (404). Only the flows removed in card 3.13 (hosted page, `aps/initialize`,
  old Apple Pay) gave APS a return URL pointing at it. The APS SDK flow sends none, so an SDK payment reaches the server
  through `record-payment`, `confirm` or `checkout:expire-sessions` (CHECK_STATUS by fort id or the server's
  merchant reference), as before.

## 2026-11-27 — checkout v1: a Tamara approval on a closed checkout is not taken (card 3.16)

Same version: no shape changes.

- `POST /v1/checkout/confirm` on an `expired` or `failed` session whose Tamara order is approved now answers
  `402 {error: "Payment not authorized", psp_status: "failed"}` (already in the contract) instead of reopening the
  session and placing the order. The server no longer authorises a Tamara order on a session that has an order, is paid
  another way or has closed, so the shopper is not charged; staff are alerted. The app already treats 402 as final.

## 2026-11-27 — devices v1: registering without a token keeps the device's link (card 3.15)

Same version: no shape changes, and the app's sign-out still unlinks (it calls `POST /v1/customer/logout` with the
session's token before registering again without it).

- `POST /v1/device-tokens/register` without `X-Customer-Token`, or with an unknown, expired or revoked one, no longer
  unlinks a device that is linked to a shopper; anyone holding the push token could send that request. Its details
  (platform, version, ...) are still refreshed. A new device is still registered unlinked. Only the linked shopper's
  sign-out, password change or account deletion unlinks it, and another shopper's valid token relinks it.
- `data.customer_linked` keeps its meaning: true only when this request's token linked the device, so it is `false` on a
  token-less registration even if the device stays linked to someone.
- `POST /v1/device-tokens/unregister` (no contract) on a device linked to an active session answers 403 unless it carries
  that shopper's `X-Customer-Token`.
- Push tokens are unique per client instead of across all clients.

## 2026-11-26 — Tap refund endpoint removed (card 3.14)

No schema changes; it was never part of the contract and the app never called it.

- `POST /v1/payments/tap/refund` is removed (404). Anyone with the app's public key could refund the client's Tap
  charges. Refunds will be a staff-only portal action (`TapService::createRefund`, in the charge's currency).

## 2026-11-26 — old wallet endpoints and the APS hosted page removed; one payment, one checkout; Tamara authorise (card 3.13)

Removals; no schema change. The app calls none of these (checked in `lib/`).

- Removed `POST /v1/payments/tap/apple-pay`, `POST /v1/payments/aps/apple-pay` and
  `POST /v1/payments/aps/apple-pay/session` (now 404). Apple Pay / Google Pay go through `POST /v1/checkout/wallet-pay`.
- Removed `POST /v1/payments/aps/initialize` (the hosted payment page that returned `access_code`, `payment_url` and
  `tokenization_url`; now 404). The app pays APS through the SDK: `POST /v1/payments/aps/sdk-token`.
- `POST /v1/payments/tap/callback`: a declined, cancelled or abandoned 3-D Secure wallet charge fails only that attempt;
  the checkout stays open, so `wallet-pay` can be called again with a new token.
- Removed `POST /v1/payments/aps/charge` (the token charge of the hosted page; it recorded no payment; now 404).
- `POST /v1/payments/aps/sdk-token`: the request's `merchant_reference` is ignored; always use the returned one (app
  `main` doesn't send it).
- `POST /v1/checkout/record-payment` answers `409` with `error: "payment_already_used"` and `message` when the
  `psp_transaction_id` is already recorded on another checkout session of the client. Final: don't retry with that id.
- `POST /v1/payments/aps/callback` answers `400` when the signed `merchant_reference` isn't one the server issued for
  the session in the `session` parameter.
- Tamara: an approved order is authorised by the server (`POST /orders/{id}/authorise`) before it counts as paid. Until
  it is, confirm answers `409 payment_pending` (or `503 psp_unavailable` when Tamara can't be reached) and
  `POST /webhooks/tamara` answers `503` so Tamara retries.
- Confirm OpenAPI: `payment_pending` only becomes `402 payment_expired` when the provider still reports the payment
  pending after the session expired (not for a paid answer without a checkable amount).

## 2026-11-26 — checkout confirm: `409 payment_review` (card 3.12)

Additive; no schema change (confirm responses have no schema in `contracts/` yet).

- `POST /v1/checkout/confirm` can answer `409` with `error: "payment_review"`, `message` and `current_status`: the
  payment provider reports a paid amount or currency other than the session total (compared at the currency's
  decimals), so no order is placed and the store checks the payment. Final: show the message ("Your payment is being
  checked by the store. The store will contact you about your order."), don't retry confirm or charge again.
- `POST /v1/checkout/record-payment` still answers 200 in that case, with `status: "pending"` and the provider's
  `psp_status`; the following confirm answers `payment_review`. `POST /v1/payments/tap/verify/{charge_id}` answers the
  same `409 payment_review`.
- Confirm answers `409 payment_pending` (with `retry_after` / Retry-After) when the provider reports the payment paid
  but gives no amount to check (or, for APS, an answer for another payment): handle it like a pending payment. Nothing
  is recorded as paid; staff are alerted if it stays so. `POST /v1/payments/tap/verify/{charge_id}` answers the same.
- `POST /webhooks/tamara` answers `503` (nothing changed, Tamara retries) when the approved order's amount can't be read
  from Tamara.

## 2026-11-26 — checkout v1: Apple Pay / Google Pay (card 3.9)

New contract `checkout/v1` (additive; nothing the app reads today changes).

- `POST /v1/checkout/wallet-pay`, body `requests/wallet_pay.schema.json`: `{session_id, psp_type, wallet, token}`.
  `wallet` is `apple_pay` (token: the PKPaymentToken object, `paymentData` decoded from the string the pay plugin gives)
  or `google_pay` (token: `paymentMethodData.tokenizationData.token`, the JSON string as Google returns it). No amount:
  the server charges the session amount. Replaces record-payment for wallets; call `POST /v1/checkout/confirm` after it.
- 200 answer `wallet_pay.schema.json`: `{ok, transaction_id, status: captured|authorized|pending, psp_type, wallet,
  redirect_url}`; `redirect_url` (3-D Secure) only when pending. A repeat call for the session answers the same payment.
- Errors `error.schema.json`: 402 `payment_declined` (session stays open), 404 `session_not_found` / `client_not_found`,
  409 `session_not_payable` (`current_status`) / `session_expiring` (under 2 minutes left: no new charge) / `payment_in_progress` (`retry_after` when a concurrent call is charging),
  422 `validation_failed` (`errors`) / `wallet_not_supported`, 502 `psp_error`, 503 `psp_unavailable` (`retry_after`).
  On 503 the shopper may have been charged: call wallet-pay again for the session after `retry_after` (up to 90 s);
  the server settles the earlier attempt with the PSP first and never charges twice.
  A call while a 3-D Secure payment is pending asks the PSP again: still pending answers it, failed or abandoned
  lets a new charge go ahead.
- `GET /v1/payment-settings`: each `payment_methods[]` gains `wallets` (`payment_wallets.schema.json`), the wallets the
  app may offer through it with their public ids: `apple_pay {psp_type, merchant_id, country_code, supported_networks,
  merchant_capabilities}`, `google_pay {psp_type, environment, gateway, gateway_merchant_id, merchant_id, merchant_name,
  allowed_card_networks, allowed_auth_methods}`. `{}` when none. Offer a wallet only from here: the older
  `supports_apple_pay` / `apple_pay_config` / `google_pay_config` / `supported_digital_wallets` keys stay but may list
  a wallet the server can't charge (e.g. APS Google Pay, Stripe).
- Fixtures: `fixtures/checkout-v1/` (wallet_pay captured, authorized, pending-3ds; one per error code; payment_wallets
  for Tap, APS and none; Apple Pay and Google Pay request bodies).

## 2026-11-26 — old app shapes removed (card 3.7; app side M3.5)

No schema changes; these were never part of the contract. The app reads only the contract shapes below.

- `GET /v1/home-layout` is removed (404). Home is `GET /v1/home` (home v2). Home tabs keep only v2 sections
  (`home_tabs.layout_data` is dropped; tabs that still had only legacy blocks were converted first).
- Cart routes (`/v1/cart`, `/v1/cart/{add,remove,update,clear}`) answer `{ok, data}` only: the legacy `cart` key
  (`lines.edges[].node`, `priceV2`) is gone.
- `GET /v1/orders/{id}/status` answers `{ok, data}` only (`data` is the commerce order, as in `customer/v1` order). The
  legacy top-level keys (`order_name`, `financial_status`, `tracking_status`, `line_items`, `fulfillments`, …) are gone;
  the staff tracking override now shows in `data.tracking_status`.
- `POST /v1/checkout/confirm` answers `order_id` and `order_number`; `shopify_order_id` / `shopify_order_name` are gone.
- Removed endpoints: `/v1/products/{id}/default-variant`, `/v1/checkout/create`, `/v1/pay`.

## 2026-11-26 — app-config v1: all page links https-only; checkout amounts keep 3 decimals (card 3.8)

No new keys; app-config stays v1. The server only narrows what it sends.

- `config.static_pages.privacy_policy`, `return_policy`, `shipping_policy`, `payment_policy` and `about_us` are now an
  `https://` URL (max 255 characters) or null, like the three card 3.5 links. The portal and onboarding accept only https;
  a non-https link stored earlier is sent as null (the three newer links are left out instead). Fixtures are unchanged
  (they already used https or null).
- Not part of a schema here, for the app: `POST /v1/checkout/session` takes `amount` with up to the currency's ISO 4217
  decimals (KWD, BHD, OMR: 3; most others: 2) and answers `amount` with exactly that many (`"10.505"` KWD, `"10.50"` AED,
  unchanged for 2-decimal currencies). An amount with more decimals than the currency has is a 422, never rounded. The
  app must send KWD/BHD/OMR totals with 3 decimals (it formats every amount with 2 today).

## 2026-11-26 — devices v1: device registration linked to the signed-in shopper (card 3.10)

New contract `devices/v1` for `POST /v1/device-tokens/register`, which had none. The response gains one key and
the request drops the unused `user_id` (ignored if sent), so the current app keeps working.

- Request (`devices/v1/requests/register.schema.json`): the body as before minus `user_id` (`push_token` required; `provider`,
  `device_type`, `platform`, `app_version`, `metadata` optional). New: send the optional `X-Customer-Token` header when
  the shopper is signed in. A valid token links the device to that shopper; no token, or an unknown, expired or revoked
  one, registers the device unlinked. Registration never fails because of the token (no 401).
- `user_id` is removed from the request (it was a portal user id and its `exists` check let anyone probe for portal
  users). The app hasn't sent it since M2.1; the server now ignores it and the request schema forbids it.
- Response (`devices/v1/register.schema.json`, 201): `data.customer_linked` (boolean) is new; `id`, `push_token`,
  `provider` and `registered_at` are as before.
- Server side, a device stops getting a shopper's pushes when that session signs out, on a password change (every device
  of the shopper; the app registers again with the new token), on account deletion, and when the session expires. A
  token renewal keeps the device linked. App side (card M3.7): register with the header after sign-in, without it after
  sign-out, and again after a password change.
- Fixtures: `fixtures/devices-v1/register.customer.json`, `register.guest.json`, `requests/register.json`.

## 2026-11-26 — payments v1: Tamara checkout through the server; no PSP secrets in payment-settings (card 3.11)

New contract `payments/v1`. Breaking for the app's Tamara flow (app card M3.9); nothing else changes.

- `GET /v1/payment-settings` no longer sends Tamara's `api_token` (the app read it as `api_token` / `merchant_token`)
  or APS's `access_code`. Tamara's `config` now holds only `merchant_url` (when set). The app must not call Tamara's
  API itself any more.
- `POST /v1/payments/aps/sdk-token` no longer answers `access_code`: `{ok, sdk_token, merchant_identifier}`. The APS
  SDK's request needs only `sdk_token`; stop reading `access_code` (app: `aps_payment_service.dart`).
- `POST /v1/payments/tamara/initialize`, body `requests/tamara_checkout.schema.json`: `{session_id, language?}`
  (`en` | `ar`, the Tamara page language, English when absent). No amount, lines or credentials: the server takes
  them from the session and the client's settings and calls Tamara with the client's token.
- 200 answer `tamara_checkout.schema.json`: `{ok, transaction_id, order_id, checkout_url, psp_type: "tamara"}`. Open
  `checkout_url` in the web view, match `checkout.return_urls.tamara` from `/v1/app-config` by prefix, then call
  `POST /v1/checkout/confirm`. A repeat call for the session answers the same checkout; it never creates a second
  Tamara order.
- Errors `error.schema.json` (`{ok: false, error, message}`, branch on `error`): 404 `session_not_found` /
  `client_not_found`; 409 `session_not_payable` (`current_status`; when `authorized`, `awaiting_confirmation`,
  `captured` or `order_created` it is already paid, call confirm) / `payment_in_progress` (`retry_after` when another
  call is creating the checkout; without it another method's payment is on the session); 422 `validation_failed`
  (`errors`) / `psp_not_configured` (hide Tamara); 502 `psp_error` (Tamara refused; nothing charged); 503
  `psp_unavailable` (`retry_after`, also in Retry-After). `psp_*` errors carry `fallback_checkout_url` (nullable).
  This replaces the endpoint's earlier `{ok: false, error: "<sentence>"}` errors and its 400 for a client without Tamara.
- `POST /v1/checkout/record-payment` with `psp_type: "tamara"` now answers 409 unless `psp_transaction_id` is the
  order `tamara/initialize` created (then it answers that payment as before).
- Fixtures: `fixtures/payments-v1/` (the created checkout, one per error code, two request bodies).

## 2026-11-26 — checkout confirm: `409 order_with_store` (card 3.6)

Additive; no schema change (checkout responses have no schema in `contracts/` yet).

- `POST /v1/checkout/confirm` can answer `409` with `error: "order_with_store"`, `message` and `current_status: "failed"`:
  the shopper paid but the store order could not be created, and the store completes it by hand. Final: show the
  message ("Your payment was received; the store is completing your order."), don't retry confirm or charge again.

## 2026-11-25 — app-config v1: per-client guest email, more page links (card 3.5 follow-up)

Additive; app-config stays v1 and every key the app reads today is unchanged.

- `config.checkout.guest_email` is now per client: the client's contact email (portal: Store details > Contact,
  `config.contact.email`) when it is a valid address, otherwise the server setting `CHECKOUT_GUEST_EMAIL` (default
  `info@yottocode.com`). The server uses the same email on the order and in PSP calls when `POST /v1/checkout/session`
  has no `customer.email`. The order status lookup accepts neither the client's contact email nor the global one as
  proof (use the phone), and an order whose email the server filled in never accepts email proof, even after the
  client or server changes the address.
- `config.static_pages` gains three optional links, edited in Store details > Policies and pages:
  `terms_and_conditions`, `faq`, `contact_us`. Each is present only when the client set it, always an `https://` URL
  (max 255 characters), and comes after the existing links. The existing `privacy_policy`, `return_policy`,
  `shipping_policy`, `payment_policy` and `about_us` are unchanged (a URL or null once Store details was saved).
  Hide a link that is absent or null. The schema now pins `static_pages`.
- Fixture `branded-grocery.json` now has a contact email (so its `guest_email` is the client's) and all eight page links.
  `default.json` is unchanged.

## 2026-11-25 — app-config v1: guest email, PSP return URLs, branded theme colours (card 3.5)

New contract `app-config/v1/app-config.schema.json` for `GET /v1/app-config`, plus a text-only note in themes v1.
Additive: every key the app reads today is unchanged; the new keys come after the client's own.

- `config.checkout` is now always present. Server-provided, always sent:
  - `guest_email`: the email for an order where the shopper gave none (server setting `CHECKOUT_GUEST_EMAIL`, default
    `info@yottocode.com`). Replaces the app's hard-coded `guest@celavogue.com`. `POST /v1/checkout/session` now accepts a
    missing or null `customer.email` and uses this email itself. A malformed email is still a 422. The order status lookup
    never accepts this email as proof (use the phone).
  - `return_urls`: `tabby {success, cancel, failure}`, `tamara {success, cancel, failure}`, `tap {redirect}`. They are
    absolute URLs on the YottoCode domain (`{APP_URL}/payments/{psp}/{outcome}`, e.g. `https://yottocode.com/payments/tamara/success`).
    They replace the app's `https://olivapp.com/tamara/{success,cancel,failure}` and `olivapp://payment/callback`. Send them
    to the PSP and match them by prefix in the web view, because PSPs append a query string. The pages show a neutral
    message only. Confirm payments with `POST /v1/checkout/confirm` as before.
  - The client's M3.1 keys (`currency`, `minimum_order_amount`, `free_delivery_threshold`) stay as they were, when set.
- `config.theme {key, colors}`: the client's theme colour tokens with its brand colours applied, the same as
  `theme.tokens.colors` in `GET /v1/home`. Absent only if the server has no theme at all. `basic.primary_color` /
  `basic.secondary_color` remain the client's raw picks.
- Brand colours (themes v1, text only; `GET /v1/home` and `/v1/app-config`): the client's primary colour replaces `primary`,
  and also `app_bar` when the theme's `app_bar` equals its primary (Grocery). The secondary colour replaces `secondary`, and
  also `accent` when the theme's `accent` equals its secondary (both built-in themes). `on_primary`, `on_app_bar` and
  `on_secondary` become `#FFFFFF` or `#000000`, whichever has the higher contrast (always at least 4.5:1). A colour that is
  unset, invalid, or equal to the theme's own leaves the theme values (and their on-colours) as they are. Colours are sent
  as `#RRGGBB` in upper case.
- Fixtures: `fixtures/app-config-v1/default.json` (Fashion, no brand colours), `branded-grocery.json` (Grocery, blue
  primary, orange secondary, M3.1 checkout keys). The home-v2 fixtures are unchanged (no brand colours).

## 2026-11-25 — catalog v1: store languages (card 2.4)

New contract `catalog/v1` with one schema; nothing existing changes. Replaces the app's hard-coded en/ar list
(`LanguageManager`) with the client's store languages.

- `GET /v1/catalog/languages` (X-App-Key; optional `X-Country` header or `country` query, like the rest of
  `/v1/catalog`) → `{ok, data: {default_language, languages: [{code, name}]}}` (`catalog/v1/languages.schema.json`,
  fixtures `fixtures/catalog-v1/languages.{en-ar,ar-default,en-only}.json`).
- Codes are `en` / `ar` only: the store's languages that YottoCode supports (regional variants such as `en-GB` count as
  their language). Never empty: a store with neither answers English only. `default_language` is the store's default
  when supported, else the first listed. `name` is the language's own name from the store (`English`, `العربية`).
- The app shows a picker only when there are two languages, and sends the chosen code as `Accept-Language`. 503 (store
  unreachable) → keep the last list.

## 2026-11-25 — customer v1 built; account deletion; cart/checkout take only YottoCode tokens (card 2.4)

Additive to customer v1 (no version change): one new endpoint, no schema shape changes. The endpoints of the entry
below are now served.

- `POST /v1/customer/delete` (token, body `requests/account_delete`: `{current_password}`) → 200 `ack`
  (`fixtures/customer-v1/ack.delete.json`). A wrong password is 422 `validation_failed` with `errors.current_password`. The store is asked
  to erase the shopper's personal data (it does so later, as its privacy rules allow); YottoCode deletes their wishlist
  and revokes all their tokens at once. 503 `store_unavailable` means nothing was deleted. Documented in `ack.schema.json`.
- **Breaking for cart and checkout** (no old builds exist): `X-Customer-Token` must be a token from
  `/v1/customer/{signup,login,token/renew}` or `profile/update`. The store's own customer token is no longer accepted,
  and `X-Shopify-Customer-Token` is no longer read. The header stays optional on cart and checkout routes; an unknown,
  expired or revoked token is a 401 in the `customer/v1` error shape (`token_invalid`), so the app signs out locally.
  After payment (`/v1/checkout/record-payment`, `/v1/checkout/confirm`) an invalid token is ignored instead, so a
  paid checkout always completes.
- A token whose store session has ended (e.g. password changed on the web store) stops working within 5 minutes on
  every route, including ones that never call the store (wishlist).
- `POST /v1/checkout/session`: `shipping_address.province` (free-text area) is kept and sent to the store with the
  order; `shipping_address.zip` is optional. A signed-in shopper's order is linked to their account, so it shows in
  `GET /v1/customer/orders`.
- `/v1/orders/{id}/status` `data` (the commerce order) gains, additively: `tracking_status`, `discount`,
  `payment_method`, `billing_address`, per line `product_id`, `image`, `options`, `unit_price`, and per address
  `province_code`, `country_code`, `area`. Line `total` is now after line discounts. The legacy top-level keys are unchanged.
- Rate limits per client (429 `rate_limited` with `retry_after`): login 5 a minute per IP and email, and 20 failed
  logins an hour per email from any IP; sign-up 3 a minute per IP; password reset 3 an hour per email and IP and 10 an
  hour per email; current-password checks (password change, account deletion) 5 a minute per customer, also counted
  as failed logins when wrong; every customer route 120 a minute per IP.

## 2026-11-25 — customer v1: accounts, addresses, order history, wishlist (card 2.4)

New contract `customer/v1`; nothing existing changes. Replaces the app's direct store calls for sign-in, profile,
addresses, order history and wishlist. Defined ahead of the backend (built in the entry above).

- Every route sits behind `X-App-Key` and reads `Accept-Language` (messages in en/ar). Signed-in routes need
  `X-Customer-Token` (the same header cart and checkout already take). Ids are opaque strings and always travel in a JSON
  body or query parameter, never in a URL path (store ids can contain `/`, `:` and `?`). Money is minor units + currency.
- Endpoints (schemas in `customer/v1/`, request bodies in `customer/v1/requests/`):
  - `POST /v1/customer/signup` (`requests/signup`) → 201 `session`; `POST /v1/customer/login` (`requests/login`) → `session`;
    `POST /v1/customer/token/renew` (token) → `session` with a new token; `POST /v1/customer/logout` (token) → `ack`;
    `POST /v1/customer/password/reset` (`requests/password_reset`) → 202 `ack`, same answer for unknown emails.
  - `GET /v1/customer/profile` → `profile`; `POST /v1/customer/profile/update` (`requests/profile_update`, partial) → `profile`.
    A password change needs `current_password` and returns a new `token` + `expires_at` (older tokens are revoked).
  - `GET /v1/customer/addresses` → `addresses`; `POST /v1/customer/addresses/create` (`requests/address_create`) → 201,
    `/update` (`requests/address_update`, full replace), `/delete` and `/set-default` (`requests/address_ref`): every write
    answers the full list (`addresses`), plus `address_id` on create/update. Not paged, at most 100.
  - `GET /v1/customer/orders?first=20&after=<cursor>` → `orders` (summaries, newest first, `first` 1–50);
    `GET /v1/customer/order?id=<id>` → `order`.
  - `GET /v1/customer/wishlist` → `wishlist`; `POST /v1/customer/wishlist/add` and `/remove` (`requests/wishlist_change`,
    1–100 ids) → `wishlist`. `add` doubles as the guest-to-account merge after sign-in.
  - Errors: one shape for every non-2xx (`error`): `{ok: false, error, message, errors?, retry_after?}`. Codes:
    401 `token_missing` / `token_invalid` / `invalid_credentials`, 404 `not_found`, 422 `validation_failed` (with
    `errors` per field) / `wishlist_full`, 429 `rate_limited` (with `retry_after` and `Retry-After`), 503 `store_unavailable`.
- Session: `{ok, token, expires_at, customer}`. The token is opaque (20–512 header-safe characters); the app renews it
  before `expires_at` and signs out locally on `token_invalid`.
- Customer: `id, email, first_name, last_name, phone (E.164 or null), accepts_marketing, default_address`.
- Saved address keys are exactly checkout's `shipping_address` keys: `first_name, last_name, address1, address2, city,
  province, province_code, country_code, zip, phone`, plus `id` and `is_default` (`province` is the free-text area, new
  to checkout; `zip` is optional, checkout still requires it). Order addresses use the same keys (all nullable), not the
  2.1 DTO's `postal_code`/`country`.
- Order: the 2.1 `CommerceOrder` (same object as `data` in `/v1/orders/{id}/status`) plus `tracking_status`, `discount`,
  `payment_method`, `billing_address`, and per line `product_id`, `image`, `options`, `unit_price`. `created_at` and
  `total` are always present for a customer's order.
- Wishlist: product ids only, newest first, at most 500, stored by YottoCode per client and customer (not in the store
  platform), so it works the same on any platform. The app loads products with `/v1/catalog/products/by-ids`.
- Fixtures: `fixtures/customer-v1/<schema>.<case>.json` (responses) and `fixtures/customer-v1/requests/<schema>.<case>.json`
  (request bodies).

## 2026-12-05 — section schedules editable in the portal (card 3.4)

No schema or fixture change: sections already carry the optional `schedule {starts_at, ends_at}` (UTC, v1.0).

- Clients now set a start and/or end per Home screen section. The portal shows and takes times in the client's
  time zone (Store details, default Asia/Dubai) and stores UTC with a trailing `Z`, as the schema requires.
  `ends_at` is always after `starts_at` when both are set. A section with neither has no `schedule` key.
- `GET /v1/home` checks schedules on every request (the 5-minute cache holds the unfiltered tab), so a section
  appears at its `starts_at` and disappears at its `ends_at` to the second. The app needs no change: it draws the
  sections it gets. A response the app keeps shows what was live when it was fetched, so refetching on resume
  picks up sections that started or ended since.
- `GET /v1/home-layout` (old shape) is unchanged: it is written at publish time and only drops sections that have
  already ended.

## 2026-11-25 — S1 security hardening: breaking request changes (card S1)

No schema or fixture change (sections, themes, home and welcome are untouched). These change what the app must
send. The product isn't launched, so there is no old-build compatibility.

- **`X-Device-ID` is required** on every cart and checkout route: `GET /v1/cart`, `POST /v1/cart/{add,remove,update,clear}`,
  `POST /v1/checkout/{create,session,record-payment,confirm}`. It's the app's random device id (a UUID): 8–255 of
  `A-Z a-z 0-9 . _ : -`. Missing or malformed: 422 `{"ok": false, "error": "device_id_required", "message": ...}`.
- **Order status needs the shopper's contact**: `GET /v1/orders/{id}/status?phone=...` or `?email=...`. Phone in any
  format (`+971 50 123 4567`, `0501234567`), email in any case. Neither sent: 422 `{"ok": false, "error": "contact_required"}`.
  A wrong phone or email gets the same 404 `{"ok": false, "error": "Order not found"}` as an unknown order.
  Limits: 10 a minute per client and IP (429). After 20 wrong phone/email attempts on one order in an hour, from any
  IP, that order answers 429 `{"ok": false, "error": "too_many_attempts"}` with `Retry-After` (seconds) until the hour is up.
- **`X-App-Key` must be the key as issued** (a UUID; letter case and surrounding spaces don't matter). Any other form,
  such as fullwidth characters, gets the same 404 as an unknown key.
  Additive: the response now has the order's contact `phone` (top level and `data.phone`).
- **The tracking override is no longer public**: `POST /v1/orders/{id}/tracking-status` needs a server-to-server
  `X-Staff-Secret` and is off (404) unless the server sets one. The app must not call it.

## 2026-12-02 — welcome v1, themes v1.2 (card 3.2)

New contract plus one additive theme field. Sections stay v1.2; theme and section `version` stay 1, and existing
payloads and fixtures stay valid.

- Added `welcome/v1/welcome.schema.json` for `GET /v1/welcome`: `{ok, version: 1, enabled, preset, screens[]}`.
  - `preset`: `single_hero` (1 screen: `image`, `title`, `text`, `button_label`), `carousel` (3 slides: `image`, `title`, `text`)
    or `benefits` (1 screen: `title`, `text`, optional `image`, 3–6 `items` of `{icon, title, text?}`).
  - `enabled: false` means the app skips the welcome screens. `preset` is null (and `screens` empty) only when the client
    never set them up.
  - Text is `{en, ar|null}`; images are `{url, ratio}` (common image) cropped to the theme ratio `welcome`.
  - `icon` is a key from a fixed set: `truck, return, secure, wallet, gift, star, support, clock, tag, leaf, heart, check`
    (never a URL). Apps draw keys they don't know as `check`, so keys can be added without a new version.
  - Apps should render however many carousel slides arrive, so the count of 3 can be relaxed later.
- Themes v1.2: `image_ratios.welcome` documented (optional); both built-in themes set it to `3:4`. The home fixtures'
  themes gain `"welcome": "3:4"`.
- `GET /v1/introduction` (old shape) keeps answering until the app has moved to `/v1/welcome` (removed in backlog B5).
  Each client's old intro was converted: banner + welcome text -> `single_hero`; a feature section with 3+ items ->
  `benefits` (icons guessed from the item titles).
- Fixtures: `fixtures/welcome-v1/` (`single-hero`, `carousel`, `benefits`, `disabled`, `not-set-up`).

## 2026-12-01 — /v1/home: published content only, unknown country ignored (card 3.1)

No schema change.

- `GET /v1/home` and `GET /v1/home-layout` serve only published content. The portal now saves edits as a draft; shoppers
  see them after the client publishes. A tab set up in the portal is hidden from the app until its first publish.
- `GET /v1/home`: an unknown `country` / `X-Country` is ignored (treated as no country) instead of a 422, so the home
  screen always loads. `/v1/catalog/*` still answers 422.
- Uploaded section images are cropped to the theme's ratio for their ratio name (e.g. Fashion `hero` = 4:5); the stored
  `{url, ratio}` shape is unchanged.

## 2026-11-30 — sections v1.2: grid sources, category link values (card 3.1)

Additive, on top of v1.1 (card M3.1 below): section `version` stays 1, existing payloads and fixtures stay valid, current app builds need no change.

- `shop_by_category` and `shop_by_brand` get an optional `props.source {type, parent?, limit?}`:
  `manual` (default; `items` as given), `menu` (category grid: the store menu's categories, top level or the children of `parent`),
  `brands` (brand grid: the store's brands), `mixed` (`items` first, then filled from the store up to `limit`, which is required).
  `props.items` may be empty when `source` is `menu`, `brands` or `mixed`.
- `source` is editor-side. `GET /v1/home` resolves it into concrete `items` (`{link, title, image?}`, at least one) and never
  sends `source`; a grid that resolves to nothing is left out. Auto items have no `image` when the store has none
  (`image` was already optional on grid items), so the app draws a text tile.
- `GET /v1/home` now reads the shopper's language and country like `/v1/catalog/*` (`Accept-Language`, `country` / `X-Country`);
  an invalid country is a 422 (changed 2026-12-01: ignored).
- Link `value` for type `category` is the category's collection id (`collection_id` in `/v1/catalog/categories`), not the
  menu item id. This matches what the 2.2 legacy converter already writes. Menu items without a collection are never
  category links. Text-only change in `common.schema.json`.
- Fixtures: `fixtures/sections-v1-sources/` holds stored (editor-side) grids with a source.

## 2026-11-26 — themes v1.1, sections v1.1 (card M3.1, Grocery)

Additive only: every new field is optional and the schema folders stay `v1` (section and theme `version` stay 1).
v1.0 payloads (the Fashion fixture, today's sections) are still valid. Apps must ignore props and tokens they don't
know, and skip section types they don't know (as before), so current app builds keep working.

- Theme v1.1 (`themes/v1/theme.schema.json`), all optional:
  - `tokens.colors`: `sale_surface`, `surface_variant`, `info`, `app_bar`, `on_app_bar`.
  - `tokens.elevation`: `{card?, bar?}`, each a shadow `{x, y, blur, spread, color}` (color may be `#RRGGBBAA`).
  - `tokens.typography.scale`: `button`, `button_small`.
  - `image_ratios`: documents the known names; adds `product`, `product_gallery`, `banner_strip`, `banner_third`,
    `tile_wide`, `tile_portrait`. Any `ratio_name` is still accepted and none is required.
- New section types (v1): `tile_rail` (image tiles linking anywhere; `label_style none|below|bar`) and
  `banner_grid` (1–6 rows of 1–3 image banners with optional `flex`; `gap` as a spacing token). `banner_pair` is kept.
- Section props, all optional: `product_rail.layout` (`card|compact`), `product_rail.countdown_ends_at` (UTC; the app
  hides the timer, not the rail, at zero), `product_rail.background` (`default|sale_surface`);
  `shop_by_category.layout` (`carousel|grid`), `.columns` (`3|4`), `.show_view_all`; `hero.style` (`full|peek`).
- `home/v2/home.schema.json` validates `tile_rail` and `banner_grid`.
- Grocery theme values now follow the Grocery Figma (black + yellow, Nunito Sans / Cairo, radius 4/8/12/pill,
  Figma ratios, new types allowed, default order from the Figma home without `announcement_bar` / `shop_by_brand`).
  `shop_by_category` max is 2, so the Figma's 4-column and 3-column category grids can both be used.
  Fashion is unchanged and does not allow the new types.
- Fixtures: `home-v2/grocery-default.json` rewritten with the new types and fields; added `sections-v1/tile_rail.json`
  and `sections-v1/banner_grid.json`.

## 2026-11-24 — sections v1, themes v1, home v2 (card 2.2)

- Added section envelope `sections/v1/section.schema.json`: `id`, `type`, `version`, `visible`, optional `schedule {starts_at, ends_at}` (UTC), `props`.
- Added shared defs `sections/v1/common.schema.json`: localized text `{en, ar|null}`, image `{url, ratio, alt?}`, link `{type: product|collection|category|brand|url, value}`, schedule, product source.
- Added section types v1: `announcement_bar`, `hero`, `shop_by_category`, `shop_by_brand`, `product_rail`, `promo_banner`, `banner_pair`.
  Legacy `/v1/home-layout` blocks map as: banner -> hero, category_grid -> shop_by_category, product_list / new_releases -> product_rail (source manual / newest), promo_card / mini_banner -> promo_banner.
- Added `themes/v1/theme.schema.json`: color, typography, radius and spacing tokens; named image ratios; allowed sections with caps; default order.
- Added `home/v2/home.schema.json` for `GET /v1/home` v2: `{ok, version: 2, theme, sections[]}`; unknown section types pass the envelope and are skipped by the app.
- Fixtures: `fixtures/sections-v1/<type>.json` (one per type), `fixtures/home-v2/fashion-default.json`, `grocery-default.json`, `unknown-section.json`.
