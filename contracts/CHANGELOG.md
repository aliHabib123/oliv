# Contract changelog

API <-> mobile app JSON contract for YottoCode. Schemas are JSON Schema draft 2020-12 with `$id` under
`https://contracts.yottocode.com/` (maps to this folder). Fixtures are validated by
`tests/Feature/Contract/HomeV2ContractTest.php`, `WelcomeV1ContractTest.php`, `CustomerV1ContractTest.php` and `CatalogV1ContractTest.php`; the mobile copy lives in `test/fixtures/contract/` of the app.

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
