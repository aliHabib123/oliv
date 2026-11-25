# Status log archive

Older lines from ROADMAP_STATUS.md Log, moved 2026-11-25.

2026-11-24 · M2.1 · pub get refresh; baseline fix (tokenizeCard, 6 stale tests) · d35894f, 804629b
2026-11-24 · M2.1 · cart + checkout stop calling Shopify directly; blocked on missing catalog/customer endpoints · d2c5e82
2026-11-24 · 2.2 · section/theme/home v2 JSON schemas, fixtures, contract test (43 tests) · 00d6071
2026-11-24 · 2.2 · Theme model, fashion + grocery seeds, tenants.theme_id (default fashion); 106 tests pass, 2 pre-existing fails · 0e32c6e
2026-11-24 · 2.2 · /v1/home v2 (theme + sections), layouts converted to sections, per-client cache instead of Cache::flush(), OpenAPI regenerated; 132 pass, 2 pre-existing fails · 42e73cf
2026-11-24 · 2.3 · naming agreed; added code renames (HomeTab, Preset) and theme picker to the checklist · —
2026-11-24 · 2.2 · mobile: contract copied with hash manifest + sync script, Dart home v2 models, 27 contract tests · eaaf478 (yottocode-app)
2026-11-24 · 2.2 · QA PASS; fixes for banner caps, cache timing, frozen migration snapshot, cache keys → review · 4bb1cf1
2026-11-24 · 2.1 · CommerceProvider interface, neutral DTOs, ShopifyProvider, CommerceManager, adapter test kit (64 tests) · 0e44894
2026-11-24 · M2.2 · section registry + widgets for 7 section types, link handler, product loader interface · e297c4b
2026-11-24 · M2.2 · /v1/home v2 service, Home screen behind FeatureFlags.homeV2 (off) · 4690386
2026-11-24 · 2.1 · catalog/search/brands/cart endpoints on the provider, checkout orders via provider, per-client commerce cache, IdCodec · 57671e7
2026-11-24 · M2.2 · theme tokens → ThemeData + ThemeManager; hard-coded colours removed from screens with a guard test · 00dec18, 83c0019, d38abbe
2026-11-24 · 2.1 · captured-session fix, no duplicate order on mark-paid retry, order status on provider, Shopify mark-paid idempotent, adapter guide · ea4f2c2, e6f0a74, 5846d18, 78f1d91
2026-11-24 · M2.2 · QA PASS → review · d38abbe
2026-11-24 · M2.1 · resumed; merged M2.2 into the card branch · 4260ce0
2026-11-24 · 2.1 · QA FAIL (out-of-stock cart lines, order search injection, no session lock); fix pass dispatched · —
2026-11-24 · 2.1 · QA fix pass: stock in cart, order search injection closed, per-session order lock, throttles + input caps, 404 for malformed ids · de74efc..6388484
2026-11-24 · 2.1 · QA re-review PASS → review · 6388484
2026-11-24 · M2.1 · catalog/search/product/brands/categories/home rails on /v1/catalog; blocked on customer-accounts decision for item 2 · 25e97c9, 8ccde6e
2026-11-24 · 2.1 · reopened for parity gaps from M2.1 · —
2026-11-24 · 2.3 · YottoCode Filament theme + on-screen renames (301 redirects) · 85448ae, 7ad3f18
2026-11-24 · 2.1 · parity pass from M2.1 (shopper context, scoped search, legacy ids, product url/brand_id) · cec8bd7, 3d0659f
2026-11-24 · M2.3 · fonts bundled + registry; Fashion presentation, section fixes, goldens · 56fc135, cfae85f
2026-11-24 · 2.1 · parity re-QA FAIL (language default forces English for current builds); fix pass dispatched · —
2026-11-24 · 2.1 · language no longer forced; light scoped-search scan + limiter · 3977d3f, 1884a03
2026-11-24 · 2.1 · final re-QA PASS → review · 1884a03
2026-11-24 · 2.3 · HomeLayout → HomeTab, Template → Preset (theme_id), tabs folded into Home screen, API snapshot tests · eba5e89, 2788904
2026-11-24 · M2.3 · Fashion = backend values; all screens' type and radii from tokens; font literal guard; first screen goldens · daad148..299b77a
2026-11-24 · 2.3 · sidebars, settings split, theme picker; payment-gateway tenant scoping fix in progress · dce48c0
2026-11-24 · 2.3 · client scoping for Payments, Card brands, Users, recent checkouts (15 tests) · 6c6e6d0
2026-11-24 · M2.3 · line heights only in sections, empty states localized, RTL fixes, 27 main-screen goldens · eb0820d..db27123
2026-11-24 · M2.3 · QA FAIL (cart total ≥1,000 not parsed → instalments hidden); fix pass dispatched · —
2026-11-24 · 2.3 · QA FAIL (old migration uses deleted model, client-name placeholder, Pint); fix pass + tenant/user policies dispatched · —
2026-11-24 · 2.3 · QA fixes: model-free migrations, idempotent renames, Tenant/User policies, app-config snapshot · ad42676, 825d8b4, 7db2783
2026-11-24 · M2.3 · QA fixes: numeric cart total (instalments back for ≥1,000), real empty-screen goldens, toast/banner type · 30c18a0, d5a1e67, 82f185e
2026-11-24 · 2.3 · QA re-review PASS → review · 7db2783
2026-11-24 · M2.3 · QA re-review PASS → review · 82f185e
2026-11-24 · 3.1 · started; merged 2.1 into the card branch · 90c3206
2026-11-24 · M3.1 · started (Figma inventory) · —
2026-11-24 · M3.1 · Grocery Figma inventory (265 frames mapped, tokens, section mapping, 21 questions) · 1d69537
2026-11-24 · 3.1 · v2 section editor + link picker (27 new tests) · a949db9
2026-11-24 · 3.1 · grid sources (menu/brands/mixed), category links store collection id · bb8f754
2026-11-24 · M3.1 · contract v1.1 + Grocery theme from Figma + grocery client settings (backend) and contract sync (mobile) · f49b7c0, 014cb7d, cd0df5a
2026-11-24 · M3.1 · store currency + minor units, server-side minimum order, category cap 2 · 9fe1c88, f9b7744, b54306d, 9c1c0ea
2026-11-24 · 3.1 · crop to ratio, draft → publish, live preview (23 tests) · e15561f
2026-11-24 · M3.1 · v1.1 models, Nunito Sans, Grocery section widgets and components, 34 goldens · 1a05672, 479c3d7
2026-11-24 · 3.1 · QA FAIL (SVG upload XSS, no store-down caching); fix pass + grocery contract merge dispatched · —
2026-11-24 · 3.1 · QA fixes + Grocery contract merged; app contract synced · e1b9607, 5f4ecbd, 0fe04ee
2026-11-24 · M3.1 · cycle 2 started (Grocery screens, cart wiring, minimum order / free delivery / ETA) · —
2026-11-24 · 2.1 · reopened for origin/pack-size metafields · —
2026-11-24 · 3.1 · re-QA FAIL (store-down flag on not-found); final fix pass allowed by Ali · —
2026-11-24 · 2.1 · origin/pack size from metafields · 1e20b49
2026-11-24 · 2.1 · map fields always objects; numeric pack sizes · 8f74374
2026-11-24 · 2.1 · metafields re-QA PASS → review · 8f74374
2026-11-24 · 3.1 · final fix pass: store-down only on real outages, amount validation, composer.lock refresh · baca763, 7087db9
2026-11-24 · 3.1 · final re-QA PASS → review · 7087db9
2026-11-24 · 3.2 · started (contract-keeper: welcome screens) · —
2026-11-24 · 3.2 · welcome screens contract v1, GET /v1/welcome, intro converted · 1a33ac2, 6ee7467
2026-11-25 · M3.1 · Grocery screens, basket wiring, minimum order / free delivery / ETA, 28 goldens · aaa7fac, 053fc72, c717d0f, b27154f
2026-11-25 · M3.1 · contract sync welcome v1 + themes v1.2 · 78fdc05
2026-11-25 · 3.2 · welcome editor, announcement bar, onboarding theme step · 35550cd, 42de2ab, dccfab8
2026-11-25 · M3.1 · Grocery design parity review · 1cb2994
2026-11-25 · 3.2 · QA PASS → review · dccfab8
2026-11-25 · S1 · card added for onboarding/API security holes found by QA; started · —
2026-11-25 · M3.1 · design parity fixes + 46 updated Grocery goldens · 967f760, d8d8dea
2026-11-25 · M3.1 · QA PASS; fix pass for basket/checkout bugs dispatched · d8d8dea
2026-11-25 · S1 · onboarding links, Shopify takeover guard, logo import, order/cart access, payment settings policy · 6738e56, 9b9ad9b, 4c3208c, 415bac2
2026-11-25 · S1 · QA FAIL (rate-limit key case bypass); fix pass dispatched · —
2026-11-25 · S1 · QA fixes: per-client rate-limit keys, per-order cap, staff reconnect, NAT64 block · 18173a2, 4b0459c
2026-11-25 · M3.1 · basket cap/early-tap/decimals/address fixes; S1 app changes · 4444c67, 911e67e
2026-11-25 · S1 · re-QA FAIL (app key variants bypass limits); final fix pass allowed by Ali · —
2026-11-25 · M3.1 · re-check FAIL (View Order id); fix pass dispatched · —
2026-11-25 · S1 · canonical app keys, tenant before throttle, per-order failed-contact lock · 1fab2b8
2026-11-25 · S1 · final re-QA PASS → review · 1fab2b8
2026-11-25 · 3.3 · started · —
2026-11-25 · M3.1 · View Order by order number, device id adoption, continue-selling lines · dac3208
2026-11-25 · M3.1 · checkout blocks only unsellable lines (all themes) · 76270b9
2026-11-25 · 2.1 · availableForSale on legacy cart lines · 0226cdb
2026-11-25 · M3.1 · final re-check PASS → review · 76270b9
2026-11-25 · M3.2 · started · —
2026-11-25 · 2.1 · availableForSale QA PASS → review · 0226cdb
2026-11-25 · 3.3 · client and staff Overview dashboards · f7b8d98
2026-11-25 · 3.3 · QA FAIL (abandoned carts tile); fix pass dispatched · —
2026-11-25 · 3.3 · QA fixes: abandoned carts, caps, attention threshold, performance · 678f583
