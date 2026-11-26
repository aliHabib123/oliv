# YottoCode Roadmap — 3 weeks, two tracks

Source of truth for Trello. **One phase = one Trello list, one card = one deliverable.** The checklist under each card becomes the Trello card checklist.
Product reasoning lives in the brief: https://claude.ai/artifact/DESpWgYze7HHDxPT5FW6MJ

## Timeline

| Week | Dates | Portal & API track | Mobile track |
|---|---|---|---|
| 1 | 16–22 Nov | ✅ Phase 1 · Foundations | ✅ Phase M1 · Stabilise the app |
| 2 | 23–29 Nov | Phase 2 · Commerce layer, themes, portal look | Phase M2 · App on YottoCode API + Fashion theme |
| 3 | 30 Nov–6 Dec | Phase 3 · Content editing + dashboards | Phase M3 · Grocery theme + release |
| After | — | Backlog: campaigns, insights, more platforms | Backlog |

Both tracks run in parallel. The only hand-off between them is the **section schema + theme contract** (card 2.2), which the mobile track consumes in M2.2.

## Conventions

- **Repo tags:** `[API]` backend · `[Portal]` Filament admin (both `~/Herd/oliv`) · `[Mobile]` Flutter app (`~/projects/yottocode-app`) · `[Ops]` tooling
- **🔑** needs a decision or action from Ali. Everything else arrives as a PR.
- **Naming** (agreed 24 Nov; "Theme" replaces the brief's "Template"; code uses the on-screen name except `Tenant` = "Client"):
  - **Theme**: an industry's look and rules (colours, fonts, radius, image ratios, allowed sections, default order). Staff own it, the client picks one.
  - **Home screen** → made of **tabs** (one per top category plus a default) → each tab holds **sections**; a section's kind is its **section type** (snake_case, e.g. `product_rail`).
  - **Preset**: ready-made content a client starts from (tab presets, welcome-screen presets), tied to one theme.
  - **Welcome screens**: the first-launch intro slides.
  - Tables `themes`, `home_tabs`, `presets`; API `/v1/home` returns `theme` + `sections`.
- A card is Done when every checklist line is true and the PR is merged.

## Daily update format

```
YottoCode — daily update · <date>
Done:        M2.1 Catalog screens on YottoCode API (PR #41)
In progress: 2.2 Section schema + themes (70%)
Next:        M2.2 Section renderer
Blocked 🔑:  M3.1 Figma has no checkout screen for grocery
```

---

## Week 1 — ✅ Done

### Phase 1 · Foundations `[Portal & API]` ✅
**1.1 Workspace, agents & skills `[Ops]`** ✅
- Both repos in one Claude session; CLAUDE.md in each
- Agents: backend-dev, portal-ui, flutter-dev, contract-keeper, qa-reviewer
- Skills: section-type, new-theme, commerce-adapter, figma-to-flutter, daily-update
- CI on both repos (Pint + tests / analyze + tests); daily update routine

**1.2 Onboarding wizard landed `[API]`** ✅
- Shopify OAuth, store info, branding, categories, reset; tests green; merged

**1.3 YottoCode rename (text) `[API]`** ✅
- Docs, OpenAPI, payment metadata renamed; roadmap + Trello set up

### Phase M1 · Stabilise the app `[Mobile]` ✅
**M1.1 Audit + clean trunk** ✅
- Audit report (branches, build health, warnings, risky areas)
- `main` is the trunk; `ms-branch-new` merged; stale branches removed 🔑
- iOS + Android debug and release builds green

**M1.2 Client-neutral app shell** ✅
- No hard-coded store domains or tokens; app boots from `X-App-Key`
- `cela_vogue_app` → neutral shell; per-client name, bundle id, icon, splash via flavors
- "Oliv" text, logos and prefixes renamed to YottoCode

---

## Week 2 — 23–29 Nov

### Phase 2 · Commerce layer, themes, portal look `[Portal & API]`
**2.1 Platform-neutral commerce layer `[API]`**
- [x] Contract DTOs: Product, Variant, Collection, Category, Brand, Cart, Order
- [x] `CommerceProvider` interface + `ShopifyProvider` (catalog, menu, cart, orders)
- [x] Endpoints for catalog, search, brands, cart; orders go through the provider
- [x] Short guide for future adapters (WooCommerce, BigCommerce, Adobe Commerce, OpenCart)

**2.2 Section schema + themes `[API]`** — hand-off to mobile
- [x] Versioned section schema: announcement bar, hero, shop by category/brand, product rail, promo banner, banner pair; text as `{en, ar}`
- [x] `Theme` model with tokens, allowed sections, default order, image ratios; seeds `fashion` + `grocery`
- [x] `/v1/home` v2 returns theme + sections; existing layouts migrated; `Cache::flush()` removed
- [x] Shared JSON fixtures tested on both sides

**2.3 Portal look & navigation `[Portal]`**
- [x] Filament theme with yottocode.com colors, type and radius (light + dark)
- [x] UI naming: Tenant → Client, Packages → Plans, Home layout → Home screen (tabs inside), Introduction → Welcome screens; stop using "layout", "block", "component", "widget" on screen (see Naming)
- [x] Code renames: `HomeLayout` → `HomeTab` (`home_tabs`); `HomeLayoutAssignments` folded into the Home screen page as tabs; `Template` → `Preset` (`presets`: `theme_id` replaces `industry`, `layout_html`/`layout_css` dropped, "Template Builder" → "Presets")
- [x] New client and staff sidebars; App Settings split into Branding · Store details · Checkout options; theme picker in Branding and on the Client form (switching allowed after a preview; sections the new theme doesn't allow are hidden, not deleted)

**2.4 Customer accounts + last direct Shopify calls `[API]`** — added 25 Nov (Ali); unblocks M2.1
- [x] Customer DTOs + `CommerceProvider` methods: sign up, log in, log out, password reset, profile, addresses, order history, wishlist (`X-Customer-Token`)
- [x] `/v1/customer/*` endpoints on the provider; contract + fixtures synced to the app
- [x] Remaining controllers that call Shopify directly go through the provider: `ProductController` (default variant), `ContentController`, old `CheckoutController`, `PaymentController` payment settings, store languages, onboarding Branding/Categories

### Phase M2 · App on YottoCode API + Fashion theme `[Mobile]`
**M2.1 App runs only on YottoCode API**
- [x] Catalog, search, product, cart and checkout call the YottoCode API
- [x] Login, profile, addresses, orders and wishlist call the YottoCode API (needs 2.4)
- [ ] Direct Shopify code (`lib/Core/Shopify`) removed; full purchase works on device

**M2.2 Theme engine**
- [x] Section renderer (`type → widget`), unknown types skipped safely
- [x] Theme tokens → `ThemeData`; no hard-coded colors in screens
- [x] Reads `/v1/home` v2 from card 2.2

**M2.3 Fashion theme, all screens**
- [x] Fashion theme captured (tokens + section widgets); backend fashion values win over today's look (Ali, 24 Nov)
- [x] Fonts bundled: Tajawal + Cairo (Arabic), Poppins; adding a font = drop the files + one registry line, no code change elsewhere
- [x] Every screen restyled from tokens: home, listing, product, search, cart, checkout, account, orders, wishlist
- [ ] Side-by-side check against current app screenshots

---

## Week 3 — 30 Nov–6 Dec

### Phase 3 · Content editing + dashboards `[Portal & API]`
**3.1 Home screen editor v2 `[Portal]`**
- [x] Sections limited to the client's theme; show/hide; drag to reorder; tabs per top category
- [x] One link picker (product, collection, category, brand, URL)
- [x] Category/brand grid sources: categories · brands · mixed · auto from menu
- [x] Image upload crops to the theme's ratio; draft → publish; live preview

**3.2 Welcome screens, announcement bar, theme choice `[Portal]`**
- [x] 3 welcome-screen presets (content only); current intro data migrated
- [x] Announcement bar section
- [x] Client picks Fashion or Grocery during onboarding

**3.4 Scheduling in the Home screen editor `[Portal]`** — pulled in from B1 (Ali, 25 Nov)
- [x] Start/end date-time per section in the editor (client's timezone), shown in the preview and on the Overview's Live now / Coming up

**3.5 Links, email and brand colours from the backend `[API]`** — was B7 (Ali, 25 Nov)
- [x] Guest checkout email in `.env` (default `info@yottocode.com`); Tap/Tamara return URLs built from `APP_URL` (yottocode.com live, yottocode.test local); both in `/v1/app-config` (contract updated + synced)
- [x] Each client's primary/secondary brand colours applied over its theme's colours in `/v1/home` and `/v1/app-config`

**S1 Security hardening before launch `[API]`** — found by QA on 24–25 Nov; all already on `main`
- [x] Onboarding: every step's GET and POST on expiring signed links; connecting Shopify refused when the client is already connected (stops Shopify-connection takeover)
- [x] Logo import: only Shopify CDN hosts, private IPs blocked, JPEG/PNG/WebP only by content (no SVG)
- [x] Order status needs the shopper's phone or email; tracking-status override staff-only; carts require `X-Device-ID`
- [x] Editors can't see payment gateway secrets

**3.3 Overview dashboards `[Portal]`**
- [x] Client Overview: sales tiles, orders chart, live content
- [x] Staff Overview: client tiles, onboarding funnel, clients needing attention

**3.6 Payment reconciliation `[API]`** — was B11 (Ali, 26 Nov)
- [ ] Before `checkout:expire-sessions` expires a `payment_initiated` session, ask the PSP; if paid, place the order (no charged shopper without an order)
- [ ] APS system-error response codes retryable, not declined; staff alert when a PSP rejects our credentials; fix `CheckoutSession::STATUS_COMPLETED` (undefined) in the Tap/APS controllers
- [ ] 🔑 Verify the PSP status tables from 2.4 in each sandbox (Ali, needs sandbox access)

**3.7 Remove old-app compatibility `[API]`** — was B5, server side (Ali, 26 Nov); app side is M3.5
- [ ] Remove `/v1/home-layout` + LegacyBlockWriter + `layout_data` sync, legacy cart/order-status shapes, `X-Shopify-Customer-Token` / `shopify_order_*` fields
- [ ] Delete unused `/v1/products/{id}/default-variant`, `/v1/checkout/create`, `/v1/pay` (stub); drop dead ShopifyStorefrontService methods
- [ ] Move Filament StoreDetails / ManagesHomeTabs / PopularProductsChart and CategorySyncService onto the commerce provider

**3.8 Webhook hardening `[API]`** — was B9 (Ali, 26 Nov)
- [ ] Shopify webhook HMAC check; the five older static page links https-only
- [ ] `checkout_sessions.amount` to 3 decimals for KWD/BHD/OMR (end to end: session, PSP calls, order)
- [ ] 🔑 Check each PSP webhook against its real signing scheme in sandbox (Tamara JWT `tamaraToken`, Tabby auth header, Tap `hashstring`, APS) (Ali, needs sandbox access)

**3.9 Apple Pay / Google Pay, server side `[API]`** — was B10 (Ali, 26 Nov); app side is M3.6
- [ ] Charge path per PSP with the wallet token, through checkout session + record-payment + confirm like card payments
- [ ] Contract for the wallet payment request synced to the app

**3.10 Push to signed-in customers, server side `[API]`** — was B8 (Ali, 26 Nov); app side is M3.7
- [ ] Device registration links the token to the customer via `X-Customer-Token`; unlinked on logout / account delete
- [ ] Send push to one customer or a customer segment from the portal

### Phase M3 · Grocery theme + release `[Mobile]`
**M3.1 Grocery theme from Figma (Grandiose UI)**
- [x] Figma inventory; gaps flagged 🔑
- [x] Grocery tokens, components and all screens (same list as M2.3)
- [x] Grocery behaviour: unit/weight display, add-to-cart stepper, minimum order message
- [x] Design parity check against Figma frames

**M3.2 Shared app features**
- [x] Welcome screens and announcement bar rendered from the API
- [x] Arabic: RTL layout and `{en, ar}` content in both themes
- [x] Push notifications open the right screen (deep links)

**M3.4 App links and brand from the backend** — was B7 (Ali, 25 Nov); needs 3.5
- [x] API base URL is a build setting, default `https://portal.yottocode.com/api`; no `portal.oliv.tech`
- [x] Guest email and Tap/Tamara return URLs read from `/v1/app-config`; `celavogue.com`, `olivapp.com`, `olivapp://` removed
- [x] Client brand colours from the backend show on top of the theme

**M3.3 Release-ready (no store accounts needed)** — split 26 Nov; the store part is M3.8
- [ ] SF Pro Text replaced by Inter (Google Fonts, bundled) on both platforms (Apple's licence covers Apple platforms only)
- [ ] Repeatable per-client build: one command takes a client config (app key, name, API URL, scheme) and builds iOS/Android; no changes to bundle ids, signing or Firebase (B4)
- [ ] Crash monitoring on, using the existing Firebase project; if it needs Firebase config changes → 🔑

**M3.5 Remove old-app compatibility, app side** — was B5 (Ali, 26 Nov); pairs with 3.7
- [ ] Remove `FeatureFlags.homeV2` (always on), the old home path and any use of legacy endpoints/shapes removed in 3.7

**M3.6 Apple Pay / Google Pay for real, app side** — was B10; needs 3.9
- [ ] Wallet payment through the new server path; turn `FeatureFlags.walletPayments` on

**M3.7 Push to signed-in customers, app side** — was B8; needs 3.10
- [ ] Register the device with `X-Customer-Token` when signed in; re-register on login/logout

**M3.8 Store release 🔑** — needs store accounts
- [ ] Signed builds per client; TestFlight + Play internal track pipeline
- [ ] Smoke test of both themes on real devices

---

## Backlog (after week 3)

| Card | Track | Contents |
|---|---|---|
| B1 Campaigns | Portal + Mobile | Scheduling (start/end), landing pages + deep links, schedule calendar, push link picker, version restore |
| B2 Arabic editing & insights | Portal | AR/EN side-by-side editing, banner tap tracking, content performance, View as client |
| B3 More commerce platforms 🔑 order | API | WooCommerce, BigCommerce, Adobe Commerce, OpenCart adapters |
| B6 Push link picker + Arabic push | Portal + API | Send push page builds `data.link = {type, value}` (product/collection/category/brand/url/order/screen) with a picker instead of free-form JSON; push-link schema in `contracts/`; Arabic headings/messages in OneSignalService. |
| B5, B8, B9, B10, B11 | — | Moved into Week 3 (Ali, 26 Nov): B11 → 3.6, B5 → 3.7 + M3.5, B9 → 3.8, B10 → 3.9 + M3.6, B8 → 3.10 + M3.7 |
| B4 Infrastructure rename 🔑 | Ops | GitHub repos/org, `~/Herd/oliv` folder, `portal.oliv.tech` domain, demo bundle id `tech.olivdemo.app`, Firebase `oliv-mobile`, Apple Pay ids |

## What needs Ali (🔑)
Branch deletions, store accounts and releases, Figma gaps, platform order, infrastructure rename, where the daily update is posted.
