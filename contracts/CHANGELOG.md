# Contract changelog

API <-> mobile app JSON contract for YottoCode. Schemas are JSON Schema draft 2020-12 with `$id` under
`https://contracts.yottocode.com/` (maps to this folder). Fixtures are validated by
`tests/Feature/Contract/HomeV2ContractTest.php`; the mobile copy lives in `test/fixtures/contract/` of the app.

## 2026-11-24 — sections v1, themes v1, home v2 (card 2.2)

- Added section envelope `sections/v1/section.schema.json`: `id`, `type`, `version`, `visible`, optional `schedule {starts_at, ends_at}` (UTC), `props`.
- Added shared defs `sections/v1/common.schema.json`: localized text `{en, ar|null}`, image `{url, ratio, alt?}`, link `{type: product|collection|category|brand|url, value}`, schedule, product source.
- Added section types v1: `announcement_bar`, `hero`, `shop_by_category`, `shop_by_brand`, `product_rail`, `promo_banner`, `banner_pair`.
  Legacy `/v1/home-layout` blocks map as: banner -> hero, category_grid -> shop_by_category, product_list / new_releases -> product_rail (source manual / newest), promo_card / mini_banner -> promo_banner.
- Added `themes/v1/theme.schema.json`: color, typography, radius and spacing tokens; named image ratios; allowed sections with caps; default order.
- Added `home/v2/home.schema.json` for `GET /v1/home` v2: `{ok, version: 2, theme, sections[]}`; unknown section types pass the envelope and are skipped by the app.
- Fixtures: `fixtures/sections-v1/<type>.json` (one per type), `fixtures/home-v2/fashion-default.json`, `grocery-default.json`, `unknown-section.json`.
