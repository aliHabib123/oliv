# Contract changelog

API <-> mobile app JSON contract for YottoCode. Schemas are JSON Schema draft 2020-12 with `$id` under
`https://contracts.yottocode.com/` (maps to this folder). Fixtures are validated by
`tests/Feature/Contract/HomeV2ContractTest.php` and `WelcomeV1ContractTest.php`; the mobile copy lives in `test/fixtures/contract/` of the app.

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
