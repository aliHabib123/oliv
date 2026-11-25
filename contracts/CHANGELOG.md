# Contract changelog

API <-> mobile app JSON contract for YottoCode. Schemas are JSON Schema draft 2020-12 with `$id` under
`https://contracts.yottocode.com/` (maps to this folder). Fixtures are validated by
`tests/Feature/Contract/HomeV2ContractTest.php`; the mobile copy lives in `test/fixtures/contract/` of the app.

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
