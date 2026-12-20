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
- [x] Before `checkout:expire-sessions` expires a `payment_initiated` session, ask the PSP; if paid, place the order (no charged shopper without an order)
- [x] APS system-error response codes retryable, not declined; staff alert when a PSP rejects our credentials; fix `CheckoutSession::STATUS_COMPLETED` (undefined) in the Tap/APS controllers
- [ ] 🔑 Verify the PSP status tables from 2.4 in each sandbox (Ali, needs sandbox access)

**3.7 Remove old-app compatibility `[API]`** — was B5, server side (Ali, 26 Nov); app side is M3.5
- [x] Remove `/v1/home-layout` + LegacyBlockWriter + `layout_data` sync, legacy cart/order-status shapes, `X-Shopify-Customer-Token` / `shopify_order_*` fields
- [x] Delete unused `/v1/products/{id}/default-variant`, `/v1/checkout/create`, `/v1/pay` (stub); drop dead ShopifyStorefrontService methods
- [x] Move Filament StoreDetails / ManagesHomeTabs / PopularProductsChart and CategorySyncService onto the commerce provider

**3.8 Webhook hardening `[API]`** — was B9 (Ali, 26 Nov)
- [x] Shopify webhook HMAC check; the five older static page links https-only
- [x] `checkout_sessions.amount` to 3 decimals for KWD/BHD/OMR (end to end: session, PSP calls, order)
- [ ] 🔑 Check each PSP webhook against its real signing scheme in sandbox (Tamara JWT `tamaraToken`, Tabby auth header, Tap `hashstring`, APS) (Ali, needs sandbox access)

**3.9 Apple Pay / Google Pay, server side `[API]`** — was B10 (Ali, 26 Nov); app side is M3.6
- [x] Charge path per PSP with the wallet token, through checkout session + record-payment + confirm like card payments
- [x] Contract for the wallet payment request synced to the app

**3.11 Tamara checkout through the server `[API]`** — security, found in M3.5 (26 Nov); app side is M3.9
- [x] Server endpoint creates the Tamara checkout (the app sends the session; the server calls Tamara with the merchant token)
- [x] Tamara `api_token` / `merchant_token` removed from `/v1/payment-settings` and every public config; audit the other PSPs' public fields the same way

**3.10 Push to signed-in customers, server side `[API]`** — was B8 (Ali, 26 Nov); app side is M3.7
- [x] Device registration links the token to the customer via `X-Customer-Token`; unlinked on logout / account delete
- [x] Send push to one customer or a customer segment from the portal

**3.12 Paid amount matches the checkout `[API]`** — was B15 (Ali, 26 Nov)
- [x] `verifyPayment()` for Tabby, Tamara, Tap and APS returns status + amount + currency (APS minor units, others decimal, via the currency exponent helpers)
- [x] Confirm, record-payment, webhooks/callbacks and the reconciler compare the paid amount and currency to the session total; on a mismatch flag for review (`amount_mismatch`) + staff alert, never place the order; also clear the `mark_paid_failed` flag when a session reaches `order_created` (from B16)
- [ ] 🔑 Confirm which amount/currency fields APS CHECK_STATUS returns, in sandbox (Ali)

**3.13 Remove old wallet endpoints + Tamara authorise `[API]`** — was B13 (Ali, 26 Nov)
- [x] Delete `/v1/payments/tap/apple-pay`, `/v1/payments/aps/apple-pay`, `/aps/apple-pay/session`; retire `/v1/payments/aps/initialize` (hosted page that returns `access_code`; the app doesn't call it)
- [x] Wallet path on 3.6: `isSystemError()` instead of `UNCLEAR_MESSAGES`, `recordPaid()` in WalletPaymentService; a declined/abandoned 3DS Tap callback fails the attempt, not the session; the expiry job settles `outcome_unknown` wallet attempts; an exception after the PSP call keeps the attempt pending
- [x] Call Tamara `POST /orders/{id}/authorise` after an `approved` notification/confirm
- [x] One payment can't pay two sessions (from 3.12 QA): APS `sessionReferences()` only from server-issued references (sdk-token / wallet `psp_session_data`), never the app's `psp_transaction_id`; drop the app-chosen `merchant_reference` in sdk-token; record-payment refuses a `(tenant, psp_type, psp_transaction_id)` already on another session (unique index); fix the OpenAPI note that `payment_pending` always becomes 402 `payment_expired`

**3.14 Shopify compliance + webhook setup `[API]`** — was B12 (Ali, 26 Nov)
- [x] Mandatory compliance webhooks: `customers/data_request`, `customers/redact`, `shop/redact` (verified with the 3.8 HMAC check)
- [x] Register webhook subscriptions in code when a client connects Shopify; per-client app secrets if clients use custom apps
- [x] `TapService::createRefund` uses the session currency, not hard-coded SAR

**3.15 Push hardening `[API]` `[Portal]`** — was B14 (Ali, 26 Nov)
- [x] One-customer push searches the store's whole customer list (CommerceProvider customer search; Shopify `read_customers`)
- [x] Re-registering a device without proof of ownership can't unlink it; `device_tokens.push_token` unique per client instead of global

**3.16 Payment and Shopify follow-ups `[API]`** — was B17 (Ali, 27 Nov)
- [x] Tamara authorise only while the session is still payable; a payment that lands on a session that already has an order alerts staff instead of being authorised
- [x] Tap callback stores only a whitelist of payload fields in `psp_session_data`
- [x] APS callback: check whether APS still calls `/v1/payments/aps/callback` for SDK payments; remove it if nothing does, keep it otherwise (if it can't be told without the sandbox → 🔑)
- [x] Shopify OAuth connect clears a leftover custom-app `shopify_client_secret` (else platform-signed webhooks for that client are rejected); custom-app clients get `shopify_connected_at` too

**3.17 Branding: one section for clients `[Portal]`** — Ali, 28 Nov
- [x] A client's Branding page has one "Branding" section (app name, logo, colours): no theme cards, theme names or switch buttons for client users; switching a theme stays staff-only on the server too
- [x] Staff keep the theme picker on the Client edit form; anywhere else a client sees a theme name (home editor, presets, hidden-section notices) is reworded without it

**3.18 Content in each client's languages `[API]` `[Portal]`** — Ali, 28 Nov; app side is M3.12
- [x] Client languages stored on the client (codes + default), filled from the store's published languages that the app supports (en, ar today, listed in one place); staff can edit them on the Client form; `/v1/catalog/languages` uses them (app-config only carries the delivery text)
- [x] Contract: `localized_text` becomes a map of language code → text (default language required, others optional); all schemas and fixtures updated, served text converted, stored `{en, ar}` content migrated
- [x] Portal: `LocalizedTextInput` draws one field per client language, labelled with the language's own name, default first and required, text direction per language; covers home sections, welcome screens and store details; no "Arabic"/"English" hard-coded in labels or help text

**3.19 Images saved as paths, not full addresses `[API]` `[Portal]`** — Ali, 4 Dec
- [x] Uploaded images (home sections, welcome screens, branding logo, app settings, presets) are stored as a file path on the storage disk; the full address is built when the API, preview or portal serves them, so changing `APP_URL` or the domain breaks nothing. Existing full addresses are converted by a migration; images on outside hosts (e.g. Shopify) stay as they are
- [x] An upload field whose stored file is missing shows as empty with a short note ("The earlier image is missing. Upload it again.") instead of loading forever; the preview shows a plain placeholder

**3.20 Firebase push `[API]` `[Portal]`** — Ali, 4 Dec; replaces OneSignal; app side is M3.13
- [x] Staff-only Firebase section on the Client form: server key (service account JSON, stored encrypted, never shown again) and the two app config files (Android `google-services.json`, iOS `GoogleService-Info.plist`) the build uses; a "Send test push" action
- [x] Push sent through Firebase Cloud Messaging (HTTP v1) with each client's own key; device tokens are Firebase tokens (`contracts/devices/v1` updated); invalid tokens are removed; OneSignal removed from the server and config
- [x] Build: per-client Firebase files can be exported for `scripts/build_client.sh` (command or download), without committing them to either repo

**3.21 Event landing pages `[API]` `[Portal]`** — Ali, 4 Dec; app side is M3.14
- [x] Contract: landing page shape (banner with image, title, text and CTA; widget sections; product scope by categories and/or brands; shopper filters), `landing_page` link type, product list endpoint with category/brand filters and paging
- [x] Portal: "Landing pages" in the sidebar's Storefront group under Home screen and Welcome screens, opening a list where clients see, add, edit and delete pages (status, dates, link); editor (title per client language, link handle, optional start/end dates, banner + CTA, widgets from the home section types, product scope), draft/publish and preview
- [x] API: `GET /v1/landing-pages/{handle}` (hidden outside its dates) and its product list through the commerce layer; landing pages selectable as a link target in home sections and push notifications

**3.22 No template choice at sign-up; template change kept as an option `[Portal]`** — Ali, 4 Dec
- [x] Sign-up wizard has no template step (Shopify → Branding → Categories → Store info → Finish); a new client starts on the default template, or the one staff set on the Client form
- [x] Branding page: one brand section (app name, logo, colours) first; under it a collapsed "App template" option showing the current template's preview, with "Change template" (previews, no industry names, confirm listing sections that would hide). Clients (owner, admin) may switch again; staff keep the picker on the Client form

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
- [x] SF Pro Text replaced by Inter (Google Fonts, bundled) on both platforms (Apple's licence covers Apple platforms only)
- [x] Repeatable per-client build: one command takes a client config (app key, name, API URL, scheme) and builds iOS/Android; no changes to bundle ids, signing or Firebase (B4)
- [x] Crash monitoring on, using the existing Firebase project; if it needs Firebase config changes → 🔑

**M3.5 Remove old-app compatibility, app side** — was B5 (Ali, 26 Nov); pairs with 3.7
- [x] Remove `FeatureFlags.homeV2` (always on), the old home path and any use of legacy endpoints/shapes removed in 3.7
- [x] APS SDK payments use the merchant reference returned by the server at sdk-token time (from 3.6); drop the app's own `oliv_` reference

**M3.6 Apple Pay / Google Pay for real, app side** — was B10; needs 3.9
- [x] Wallet payment through the new server path; turn `FeatureFlags.walletPayments` on (sync `contracts/checkout/v1` from 3.9 first)
- [x] Every amount the app sends or shows uses the currency's decimals (KWD/BHD/OMR = 3): APS `payWithSdk` ×100, `toStringAsFixed(2)` in payment_view_model, Tap and Tamara services; matches 3.8; sync the 3.8 app-config contract (older page links https-or-null). Until this lands, APS SDK charges in KWD/BHD/OMR are 10× too small

**M3.7 Push to signed-in customers, app side** — was B8; needs 3.10
- [x] Register the device with `X-Customer-Token` when signed in; re-register on login/logout and after a password change; sync `contracts/devices/v1` from 3.10; stop sending `user_id`

**M3.9 Tamara checkout through the server** — needs 3.11
- [x] App starts Tamara checkout via the YottoCode API only; no Tamara token or direct Tamara API call in the app (POST /v1/payments/tamara/initialize from 3.11; sync `contracts/payments/v1`)
- [x] Stop reading APS `access_code` (removed from sdk-token in 3.11); remove the APS/Tap token and hash prints still in aps_payment_service.dart / payment_service.dart if M3.5 hasn't

**M3.10 App checkout follow-ups** — was B16 (Ali, 26 Nov); server part is in 3.12
- [x] Handle 409 `order_with_store` from confirm: "Your payment was received; the store is completing your order" (en/ar), no confirm retry, no new charge; handle `payment_pending` the same way if still missing
- [x] Wallet edge cases from M3.6 QA: same person with a new cart id (guest → customer sign-in, country switch) confirms the kept wallet session before a new charge, without resetting the new cart; an unclear 3DS-closed attempt isn't shown as "being confirmed"; `retryPending` clears `WalletRetryStore.current`

**M3.11 App follow-ups** — was B17 (Ali, 27 Nov)
- [x] Handle 409 `payment_already_used` from record-payment: final, no retry with that id, en/ar message
- [x] A failed server sign-out (`POST /v1/customer/logout`) is retried on the next start/resume, so the device doesn't stay linked to the shopper (since 3.15 a guest re-register no longer unlinks)

**M3.12 Content in each client's languages, app side** — Ali, 28 Nov; needs 3.18
- [x] Sync the 3.18 contracts; read the language map everywhere content is shown: the shopper's language, else the client's default language, else any
- [x] No content code assumes en/ar or falls back to English; the language picker and RTL follow the client's languages

**M3.13 Firebase push, app side** — Ali, 4 Dec; needs 3.20
- [x] Push through Firebase Messaging (`firebase_messaging`); `onesignal_flutter` removed; device registration sends the Firebase token (sync `contracts/devices/v1`); tapping a push opens the right screen as before
- [x] `scripts/build_client.sh` takes each client's Firebase files from the client config (outside the repo) and uses them for that build; the files in the repo stay as they are

**M3.14 Event landing pages, app side** — Ali, 4 Dec; needs 3.21
- [x] Landing page screen: banner with CTA, widget sections, product grid with paging and category/brand filter chips; opened from `landing_page` links in sections and from push
- [x] Both themes; Arabic/RTL; empty and expired states

**M3.8 Store release 🔑** — needs store accounts
- [ ] Signed builds per client; TestFlight + Play internal track pipeline
- [ ] Smoke test of both themes on real devices

---

## Week 4 — 7–13 Dec (Ali, 5 Dec: work on `main`)

### Phase 4 · Launch readiness `[Portal & API]`
**4.1 Payment and sign-out follow-ups `[API]`** — was B18
- [x] Server items of B18: paid-elsewhere check on every `recordPaid`; log/alert a Tamara approval dropped on an `amount_mismatch` session; 402 OpenAPI text; APS `sha_response_phrase` optional

**4.2 Payment "Test connection" button `[Portal]` `[API]`** — was B19
- [x] "Test connection" on each payment provider (Tabby, Tamara, Tap, APS): one call with the saved keys per Test Mode, shows OK or the provider's error in plain words; no payment made; tests with faked provider answers

**4.3 Launch infrastructure in code `[API]`** — code part of B24; servers/Forge stay 🔑
- [x] Cache, queue and locks work on Redis (config + `.env.example`), database kept as local default; scheduled tasks `onOneServer()`; `public` disk can point at S3-compatible storage (R2) by config only; tests pass on both

### Phase M4 · App quality `[Mobile]`
**M4.1 Reliable screenshot tests**
- [x] Golden tests load the app's bundled fonts (test config), so they render the same on every machine; CI Flutter pin raised to the local version (3.50.1); all goldens regenerated once and passing (incl. the 5 Dec even-spacing change on home and landing)

**M4.2 Per-client app icon and splash screen** — part of B27
- [x] `scripts/build_client.sh` sets each client's app icon and native splash from the client config (no `oliv_splash_1024.png` / shared `store-icon.png` in client builds); a client without its own uses a neutral YottoCode default

**M4.3 Sign-out follow-up** — app part of B18
- [x] Re-check the sign-out counter after the `saveSession` write in `_renew` and hand a late token to `PendingServerLogouts`, with a test

---

## Week 5 — 14–20 Dec (Ali, 6 Dec)

### Phase 5 · Client self-service `[Portal & API]`
**5.1 App icon and splash upload `[Portal]` `[API]`** — Ali, 6 Dec; app side is M5.2; part of B27
- [x] Staff-only "App icon and splash" section on the Client form, next to Firebase: app icon (square PNG, at least 1024 px, no transparency), splash image and splash background colour; checked on upload, stored as paths (as 3.19), preview shown
- [x] `php artisan client:app-assets <client> <folder>` exports the icon and splash files plus their colours in the shape `scripts/build_client.sh` reads (M4.2's client config `icon {image, background}` / `splash {image, color}`), like `client:firebase-files`; a client without its own gets no entry, so the build uses the YottoCode default

**5.2 Payment "Test payment" button `[Portal]` `[API]`** — was B20; needs 4.2
- [x] In Test Mode only, a "Test payment" button per provider (Tabby, Tamara, Tap, Amazon Payment Services) creates a small sandbox payment through the provider's hosted payment page and opens it for staff; the page then shows whether the payment and its webhook/confirmation came back. Server side only; tests with faked provider answers

**5.3 App status on the dashboard + emails `[Portal]` `[API]`** — was B22
- [x] App status on the client: Setting up → Ready to publish → Building → In review → Needs your action (reason in plain words) → Live; staff change it on the Client form; shown as a section on the client's dashboard
- [x] The client's owner gets an email on every status change (queued, in the client's default language)

**5.4 "Ready to publish" checklist `[Portal]`** — was B23; needs 5.1, 5.3
- [x] Client dashboard checklist of what is done and missing: Shopify connected, a payment provider that passed "Test connection" (4.2), home screen published, branding and store details filled in, app icon and splash uploaded (5.1); each line links to its page. Store listing and Apple/Google invites are added when B28/B21 exist
- [x] When every line is ticked, the status moves from Setting up to Ready to publish (5.3) and staff are notified

**5.5 Setup guides in the portal `[Portal]`** — was B21 (text first)
- [x] Short written guides linked next to the form they explain: each payment provider (where its keys are and which portal field each goes in), the home screen editor, creating a Firebase project and adding YottoCode as Owner, opening Apple and Google developer accounts and inviting YottoCode; Shopify step help (products must be published to the app's sales channel). Places for screenshots marked; screenshots and videos later 🔑

### Phase M5 · Build pipeline `[Mobile]`
**M5.1 CI skips the screenshot tests** — Ali, 6 Dec
- [x] Screenshot (golden) tests are tagged `golden`; the CI test job on Linux runs `flutter test --exclude-tags golden`, so CI is green while the reference images are made on macOS; how to run and update the screenshot tests locally is written in the app's CLAUDE.md/README

**M5.2 Build uses the portal's icon and splash** — needs 5.1
- [x] `scripts/build_client.sh` (or the step before it) runs `client:app-assets` for the client and uses its files; documented in the build guide. Fixes the M4.2 QA LOWs: wait for the generator child to exit on Ctrl-C; after a hard kill, restore only files the build itself recorded

---

## Week 6 — 21–27 Dec (Ali, 6 Dec decisions)

### Phase 6 · Client control and design system `[Portal & API]`
**6.1 Icon and splash from the client's own branding `[Portal]` `[API]`** — Ali, 6 Dec; app side is M6.1
- [x] Client users (owner, admin) upload the app icon and splash image on their Branding page (staff keep it on the Client form); the separate icon background colour from 5.1 is removed: the icon background is the client's brand **accent** colour
- [x] A splash or icon that is too small, not square or otherwise invalid is refused on upload; without a valid icon and splash the client is not "Ready to publish" (5.4 lines updated)
- [x] `client:app-assets` exports the icon, the splash, the splash colour and the accent colour as the icon background; the portal's data always wins over anything in `clients/<client>.json`

**6.2 Status, checklist and payment-provider rules `[Portal]` `[API]`** — Ali, 6 Dec (5.3/5.4 questions)
- [x] App status stays out of the mobile API; clients in "Needs your action" appear on the staff attention list
- [x] Status emails name a support address from config (`YOTTOCODE_SUPPORT_EMAIL`, default info@yottocode.com) and set it as reply-to
- [x] "Ready to publish" needs a payment provider that passed "Test connection" with **live** keys, and store details name, contact email and phone
- [x] Stripe, PayPal and Telr are hidden from new clients (no Test connection for them); existing gateways keep working

**6.3 Payment and Shopify clean-ups `[API]` `[Portal]`** — Ali, 6 Dec (recommendations accepted)
- [x] Remove APS `sha_response_phrase` completely (field, config, docs, tests)
- [x] `shopify_client_secret` stored encrypted (cast + migration that encrypts existing values)
- [x] Clients can reconnect Shopify from a portal page (Store details or Integrations), not only from the sign-up link
- [x] Recorded as accepted, no code change: paid-twice alert also from webhooks; late Tamara approval not charged + staff alert; shop/redact keeps the client with emptied financial records; text only in a removed language dropped on next save

**6.4 Portal clean-ups `[Portal]`** — Ali, 6 Dec (2.3 questions)
- [x] Delete the old JSON home layouts in `storage/app/templates` and any code that reads them
- [x] Payment provider secret keys visible only to client owners and staff, not editors (masked + not sent to the page)
- [x] Sidebar "Users" renamed "Team"; the onboarding Theme page's old inline navy styles moved to the portal styling

**6.5 Design system page `[Portal]` `[API]`** — Ali, 6 Dec; app side is M6.2
- [x] Staff-only "Design system" page per theme: spacing scale and section gap (one gap used everywhere on Home, also above the first section), font weights for heading/price/button, and colour roles (which brand colour is used for selected tabs, prices, buttons); served in the theme in `/v1/home` (contract updated)
- [x] Defaults: Fashion selected tabs and prices use the accent colour; Grocery keeps its current weights; every theme uses its standard section gap

**6.6 Reset my store `[Portal]` `[API]`** — Ali, 6 Dec
- [x] "Reset store" for the client owner (in Store details, danger zone): typed confirmation with the store name, then every piece of the client's data is deleted (home tabs, welcome screens, landing pages, branding and uploaded files, categories, payment providers, Firebase files, Shopify connection and webhooks, devices, carts and checkouts, app status) and the owner lands on step 1 of onboarding; the owner's login and team stay
- [x] Not offered once the app status is Live (staff can still reset from the Client form); runs as one queued job, logged for staff; tests prove nothing of the client is left and other clients are untouched

**6.8 Sign-up and payment flow, end to end `[Portal]` `[API]`** — Ali, 7 Dec; runs before 6.7 so its 🔑 items land in the launch checklist
- [x] Onboarding opens only after Stripe confirms payment: the success page checks the Checkout session is paid, and the onboarding steps refuse a client whose subscription isn't active (a "payment being confirmed" page that refreshes, not an error)
- [x] A paid client can't lose their way in: the welcome email carries a fresh onboarding link, and an owner who signs in to the portal before finishing onboarding is sent to the step they stopped at (no dead end when the success tab is closed or the link has expired)
- [x] Emails sent in YottoCode styling, replacing the commented-out TODOs in `SubscriptionController`: welcome (with the onboarding link), payment receipt, payment failed, subscription cancelled; queued; each sent once per Stripe event (webhook retries don't send twice)
- [x] Tests: registration validation, Stripe webhook events (checkout completed, invoice paid / failed, subscription updated / deleted) with signature checks and idempotency, and one feature test from registration → paid → every onboarding step → Finish → portal login. 🔑 One full run in Stripe test mode in the browser (card 4242…, plus a declined card)

**6.7 Launch checklist document `[Ops]`**
- [x] `documentation/LAUNCH_CHECKLIST.md`: every pre-deploy and pre-launch 🔑 from ROADMAP_STATUS and card-notes in one place, grouped: security (rotate the Storefront token, Tamara tokens, APS access codes; clear the APS Transaction Feedback URL), sandbox checks per payment provider, Shopify app settings (scopes, protected customer data, compliance URLs), deploy steps (migrations, commands, workers), and one real-phone test pass (iPhone + Android) built from the device checks in card-notes

**6.9 Billing grace period and email logo `[API]` `[Portal]`** — Ali, 7 Dec (6.8 questions)
- [x] A failed renewal keeps the client's app working for 7 days: record when the client went past due; the app API (`ResolveTenantFromAppKey`) accepts a past-due client until 7 days after the first failed payment, then stops; paying ends the grace; the payment-failed email states the date the app will stop; staff Overview shows the days left; tests at day 0, 6 and 8 and after payment
- [x] Billing emails show a PNG YottoCode logo in the header (made from the SVG, sized for retina, served from a public URL that works in Gmail); support/reply-to stays info@yottocode.com (config `yottocode.support_email`)
- [x] Client app builds take their design values from the client's theme: an export (with `client:app-assets` or alongside it) writes the client's theme tokens (spacing, section gap, font weights, colour roles) for the build, so there is no app-wide default to decide (Ali: per client, pulled at build time)

**6.10 Owner stays signed in after sign-up `[API]`** — Ali, 11 Dec (tested the wizard)
- [x] Sign-up signs the new owner in (session) right after the account is created, so the wizard's last screen opens the portal without a login. The portal stays closed until Stripe confirms payment (`RequirePaidSignUp` already holds an unpaid owner on the payment page); Finish links to `/admin`
- [x] Tests: sign-up → paid → wizard → Finish → portal with no login prompt; an owner who never paid still lands on the payment page; opening the wizard link from another browser still works (login only then)

**6.11 Wizard steps show a preview and a short description `[Portal]`** — Ali, 11 Dec; needs 6.14 (the shared phone frame)
- [x] Every wizard step (Branding, Categories, Store info, and Template from 6.13) has a one-line description of what it changes and where it shows in the app
- [x] A phone preview beside each form updates as the client types or picks: app name, logo and colours (Branding); top categories (Categories); contact and policy links (Store info). Same look as the app, drawn from the client's theme; works on a narrow screen (preview under the form)
- [x] Tests for the data each preview reads; screenshots of every step recorded in the card notes

**6.12 Category step wording and help `[Portal]`** — Ali, 11 Dec
- [x] "Choose your main categories" and the text mentioning `flutter-menu` / "App Settings" replaced with plain wording: what the categories are (the tabs and shortcuts shoppers use to browse), where they show in the app, how many to pick and in what order, and that they can be changed later in the portal
- [x] An information icon with a short help text on the step, and the preview from 6.11
- [x] The same wording is used on the portal page where the client edits categories later

**6.13 Choose an industry and a template, start with filled screens `[Portal]` `[API]`** — Ali, 11 Dec; reverses the "no template step" part of 3.22
- [x] A new wizard step after Connect store: choose the industry (one per theme, plain names), then a template (preview of each). Skipping is not possible: a client always leaves the wizard with a template
- [x] The chosen theme and template fill the client's Home screen with starter content (sections and sample content from the template, using the client's own Shopify collections and products where the section needs them), so the Home screen is never empty. Check every theme has at least one ready template and add the missing starter content
- [x] Branding preview (6.11) uses the chosen theme; changing the template later keeps working as in 3.22 (confirm sections that would hide)
- [x] Tests: each industry and template combination produces a non-empty Home; staff-set template on the Client form is used when the client skips nothing new

**6.14 One standard phone frame and previews that match the app `[Portal]`** — Ali, 11 Dec
- [x] One shared phone-frame component (device outline, notch, status bar, safe area, fixed screen size) used by every preview: Home screen, welcome screens, landing pages, notifications, theme/template previews, Branding and every wizard step. Today each view builds its own frame (`.yc-phone` in some, other markup elsewhere); no preview keeps its own
- [x] Previews are drawn from the same theme values as the app (fonts, colour roles, spacing, section gap, image ratios, buttons) so they match the Flutter screens; compare each preview with the app's golden image for the same section and list or fix the differences. Sections the portal can't draw exactly are marked in the card notes
- [x] Screenshots of every preview in the card notes; wizard steps (6.11) and the template step (6.13) use this component

**6.15 Welcome screens preview follows the slide being edited `[Portal]`** — Ali, 11 Dec
- [x] With the 3-slide carousel, the preview shows the slide whose fields the client is editing (focusing or typing in slide 2 or 3 shows slide 2 or 3 at once); today only slide 1 is visible, so the content of slides 2 and 3 can't be seen while typing
- [x] The slide dots and the Next button in the preview also switch the shown slide; the slide stays where the client left it after a draft update
- [x] Tests for the preview state (slide chosen by the edited field, dots, out-of-range slide) and a screenshot per slide in the card notes

**6.16 Edit categories in the portal, no Shopify menu editing `[Portal]` `[API]`** — Ali, 12 Dec
- [x] Store details > Categories: the client ticks and reorders their collections with the same picker and phone preview as the wizard (6.11/6.12), and Save writes the store's category menu through the connection (the same `replaceCategories` the wizard uses: Shopify menu create/update), so the client never edits `flutter-menu` in Shopify by hand; "Update categories from Shopify" stays only for changes made in Shopify
- [x] The saved selection (`categories.collection_ids`) and the Shopify menu stay in step in both directions: a sync from Shopify updates the selection; a save updates the menu; a failed Shopify write shows a plain error and keeps the old selection
- [x] The Shopify-menu instructions (Store details text, Home screen tabs hint, guide, "No categories found" warning) change to "pick your categories here"; the name `flutter-menu` appears only in staff-facing text
- [x] Tests: save writes the menu (Shopify mocked), failure leaves selection unchanged, reorder order is saved, owner/admin allowed and editors per the existing permission rules

### Phase M6 · App follows the client's design `[Mobile]`
**M6.1 Client builds always use the client's icon and splash** — needs 6.1
- [x] `scripts/build_client.sh` stops when the client has no valid icon or splash (no YottoCode fallback in client builds; the default stays only for dev/demo builds); icon background is the exported accent colour; portal data wins over `clients/<client>.json`

**M6.2 Design system values from the theme** — needs 6.5
- [x] The app reads spacing, section gap, font weights and colour roles from the served theme (contract synced); selected tabs and prices use the role colour; goldens updated

**M6.4 Build-time design values** — needs 6.9 item 3
- [x] `scripts/build_client.sh` pulls the client's theme design values from the portal export and bakes them in as the build's starting theme (used until `/v1/home` loads and when offline), replacing the generic fallback weights/roles/gap for client builds; dev/demo builds keep the fallback; goldens/tests updated

**M6.3 Remove the OneSignal leftovers from Xcode**
- [x] OneSignal notification extension target, Podfile block and app group removed from the iOS project; build still works on the simulator

## Week 7 — 28 Dec–3 Jan (Ali, 14 Dec)

### Phase 7 · Plans, extras and real prices `[Portal & API]`
Source: Figma "YottoCode (WIP) Copy", Desktop - Pricing (node 4706:15). All prices AED, before VAT. Product not launched: prod has only test sign-ups.

| Plan | Monthly | Yearly (1 month free) | Setup, once | Monthly users | Server calls a month | Support and updates |
|---|---|---|---|---|---|---|
| Starter: For stores launching their first app. | 1,299 | 14,289 | 990 | 5,000 | About 1.5 million | Up to 1.5 hours a month |
| Growth (Most popular): For growing stores with steady monthly traffic. | 2,499 | 27,489 | 990 | 10,000 | About 3 million | Up to 2 hours a month |
| Scale: For established stores with a large customer base. | 3,950 | 43,450 | 990 | 50,000 | About 15 million | Up to 3 hours a month |

Extras (one-time, bought at sign-up or again any time from the dashboard): Extra work AED 185 per hour ("Banners, images, texts and features made just for you."); We open your store accounts AED 370 one time ("We open your Apple and Google accounts for you. Apple and Google fees are paid by you."); Extra store review round AED 185 per hour ("Only when a store rejects your app because of your own content, such as text or images."). Optional add-ons, priced on request: Advanced push notifications, Watermark removal, WhatsApp support, Custom integrations, Splash screen and home page design.

**7.1 Each plan has its own prices `[API]` `[Portal]`** — Ali, 14 Dec
- [x] `package_pricing` gets a `package_id` (unique per plan + country, replacing the unique `country_code`); `Package` has its pricing per country; `CountryPricingService::getPackagePricing()` takes the plan, and the payment step charges the subscription's own plan (monthly or yearly price, plus that plan's setup fee). No code path reads "the" package pricing or `$packages->first()` any more
- [x] The default pricing country is AE (config, not the hard-coded `'US'`); the staff Plan pricing page picks the plan per row
- [x] Tests: two plans in the same country charge different amounts at Stripe Checkout (monthly and yearly, setup fee on the first invoice only); a plan without pricing for the country gives the friendly error

**7.2 Extras are one-time purchases `[API]` `[Portal]`** — Ali, 14 Dec; needs 7.1
- [x] An add-on is either recurring or one-time (`once` or `per hour`), with one price per country for one-time ones; the staff Add-ons pages show and edit this
- [x] At sign-up, chosen extras are charged once on the first invoice (no `recurring` on their Checkout line); hourly extras take a number of hours
- [x] In the client dashboard an Extras page replaces the dummy `TenantAddonController::subscribe`: the owner buys an extra (again, as often as needed) through Stripe Checkout in payment mode; the purchase is recorded only when Stripe confirms it (`checkout.session.completed`, idempotent like 6.8), with quantity, amount, currency and Checkout session id; staff see each client's purchases on the Client page; a receipt email is sent as in 6.8
- [x] Priced-on-request add-ons can't be bought online: they show "Ask for a price" (mail to `yottocode.support_email`)
- [x] Tests: sign-up with an extra (charged once), dashboard purchase paid / abandoned / webhook replayed, hourly quantity, on-request add-on can't be bought

**7.3 Plan choice on sign-up `[Portal]`** — Ali, 14 Dec; needs 7.1, 7.2
- [x] `/subscriptions` shows the three plans as in the Figma Pricing frame (node 4706:82): Pay monthly / Pay yearly toggle, old price struck through on yearly, "Billed AED 14,289 once a year. 1 month free.", "+ AED 990 setup, one time", "First year in total", features, Growth marked Most popular; then the extras (7.2); the summary and "due today" follow the chosen plan and extras
- [x] `?plan=starter|growth|scale&billing=monthly|yearly` preselects, so the marketing site's "Choose Starter/Growth/Scale" buttons can link straight in; the submitted `package_id` must be an active plan priced in the pricing country (from 7.1 QA)
- [x] AED shown with the currency sign used in the design if the font has it, else "AED"; works on a narrow screen
- [x] Tests: each plan and period reaches Checkout with the right amount; query preselect; an inactive plan is refused. Screenshots in the card notes

**7.4 Plans seeder for production `[API]`** — Ali, 14 Dec; needs 7.1, 7.2, 7.3
- [x] `PlansSeeder`, run on prod with `php artisan db:seed --class=PlansSeeder --force`: creates or updates Starter, Growth and Scale (name, description, features, sort order, AE prices from the table above), the three extras with their AE one-time prices, and the five priced-on-request add-ons
- [x] Deletes every other package and add-on (the placeholders), with their test subscriptions and client add-ons (Ali: prod has test data only); switches off plan and add-on pricing for countries other than AE; runs in one transaction and prints what it created, updated and deleted
- [x] The staff Plan pricing hint "Usually 30% off monthly price × 12" is reworded (the real saving is per plan, about 8%) (from 7.1 QA); the staff pricing forms show `Country::priceLabel()` instead of the stored symbol (from 7.3 QA)
- [x] Seed with `slug` (starter/growth/scale), `is_popular` (Growth only) and `features` as a plain list in the design's order (7.3 schema)
- [x] Safe to run again (same result on a second run); not called from `DatabaseSeeder`; the deploy step is added to `documentation/LAUNCH_CHECKLIST.md`
- [x] Tests: fresh database, database with placeholders and a test subscription, and a second run

---

## Week 8 — 4–10 Jan (Ali, 19 Dec: tested sign-up → portal on portal.yottocode.com)

### Phase 8 · Guided setup and easier editors `[Portal & API]`
Applies to every card below (Ali: "best practice everywhere"): plain words, one primary action per screen, every field explained where it is, empty states that say what to do next, keyboard and narrow-screen friendly, nothing that only staff understand (no JSON, no Shopify handles). Each card records before/after screenshots in its card notes.
App side (Ali, 19 Dec: "make sure the changes are applied in the mobile app as well"): every card that changes what shoppers see or do has an M8 card, and the portal card isn't done until its contract change is synced to `contracts/` (contract-keeper). The portal card's notes list the app impact; if something new turns up, a new M8 card is added rather than left out.

**8.1 Template step is never empty `[API]` `[Portal]`** — Ali, 19 Dec (prod showed "What kind of store do you run?" with no choices)
- [x] Cause: the industry list only shows themes that have starter templates, and `StarterPresetSeeder` runs only from `DatabaseSeeder`, never on prod. Ship the starter templates with a migration (or a deploy step that always runs) that adds the missing ones, as `ThemeSeeder` content is shipped; add it to `deploy.yml` / LAUNCH_CHECKLIST if it stays a seeder
- [x] If no industry has a template, the step doesn't show an empty form: it shows "We're preparing your templates" with a support link, and staff get an alert; Save & continue is disabled until a template is picked
- [x] Tests: fresh database after `migrate` alone offers every industry with at least one template; empty-presets case shows the message, not an empty form

**8.2 Setup checklist first, portal unlocked step by step `[Portal]`** — Ali, 19 Dec; needs 8.1
- [x] After sign-in, a client who hasn't finished setup lands on a **Setup** page: one numbered checklist in the order it must be done, each step with what it is, why it matters, how long it takes, its status (to do / done / needs attention) and one button that opens it. The current step is highlighted; later critical steps are locked until the ones before are done
- [x] Critical steps (lock the rest of the portal until done): Connect your store → Industry and template → Branding (name, logo, colours, icon, splash) → Top-level categories and Home layout (8.7) → Store details. Before-publish steps (shown, not locking; Ali, 19 Dec: clients already have their payment accounts): payment provider passing Test connection (or Shopify checkout, 8.13), Firebase, analytics (8.11), Google/Apple sign-in (8.12), Home screen published. Merges the 5.4 "Ready to publish" checklist and the onboarding wizard into this one list; one source of truth for what "done" means
- [x] Until the critical steps are done, every other sidebar item is shown disabled with a lock and the tooltip "Finish setup first" (server-side too: the pages redirect to Setup, not only hidden links). Afterwards Setup stays in the sidebar with a progress ring until the app is published
- [x] Tests: each lock, step order, a direct URL to a locked page redirects to Setup, staff are never locked

**8.3 Connect store explains Shopify errors `[Portal]`** — Ali, 19 Dec ("[TFA] Unauthorized Access" in one browser, worked in another)
- [x] The Connect store step tells the client before they click: sign in to Shopify as the store owner or a staff account with app permissions; if the store requires two-step authentication, that Shopify account must have it turned on (Shopify > Settings > Users and permissions, or the account's Security page); use the browser where you're signed in to that store
- [x] A refused or failed Shopify return (`error=access_denied`, bad state, missing scopes) lands back on the step with a plain message and a Try again button, not an error page; a short guide entry in the 5.5 guides covers the 2FA case

**8.4 Industry and template picker `[Portal]` `[API]`** — Ali, 19 Dec; needs 8.1, 8.5 (phone frame)
- [x] Two clear steps on one page: 1) industry as large cards (icon or image, name, examples like "Clothing, shoes, accessories"); 2) that industry's templates (up to 3) as real phone previews side by side, each with a name and "Best for …" line; selected state obvious; Preview opens a larger phone with the template's Home scrolled
- [x] Built for many industries: industries come from the themes table with a staff-set name, description, icon and order; staff can't publish more than 3 templates per industry; an industry with no template is hidden (8.1)
- [x] The same picker is used when the client changes template later (with the 3.22 confirm for sections that would hide)
- [x] Tests: industries listed in staff order, 3-template limit, choice saved, change-later confirm

**8.5 One editor layout: compact form left, fixed real phone right `[Portal]`** — Ali, 19 Dec; base for 8.6–8.10
- [x] A shared editor layout used by every page that has a preview: the phone preview is fixed (sticky) on the right and always fully visible, scaled to fit the window height; the form scrolls on the left
- [x] The phone uses a real device frame and ratio (iPhone 15 class, 393 × 852 points, Dynamic Island, rounded screen, home indicator), replacing 6.14's frame that is cut off at the bottom; screen content is drawn at the real point size and scaled, so text and spacing match the app
- [x] Left panel is compact: narrower column, smaller section headers, collapsible groups (one open at a time by default), helper text on hover/focus instead of long paragraphs, sticky Save/Publish bar at the top of the form
- [x] Linked editing: focusing a field highlights the part of the phone it changes; clicking a part of the phone opens its fields
- [x] Narrow screens: preview becomes a "Preview" button that opens it in a drawer
- [x] Tests for the layout component; screenshots at 1280, 1440 and 1920 wide

**8.6 Branding with a live phone `[Portal]`** — Ali, 19 Dec; needs 8.5
- [x] Wizard Branding step and the Branding page use 8.5: the phone shows the client's Home (from their template) with their app name, logo, colours and fonts as they change; hovering a colour shows where it's used (buttons, prices, selected tab)
- [x] A toggle under the phone switches between Home, Product and Cart screens and the app icon on a home screen, so every branding choice can be seen where it shows

**8.7 Top-level categories and Home layout `[Portal]` `[API]`** — Ali, 19 Dec; needs 8.5
- [x] The step and page are called **Top-level categories**, with a short description under the title ("The first groups shoppers see and browse from, like Men, Women and Kids, or Fruit & veg, Dairy and Bakery") and industry-specific examples; the client ticks and orders their Shopify collections (as 6.16) and the phone shows them as they will appear
- [x] Then one question with two picture cards: **One Home screen for everyone** or **A Home screen for each top-level category** (shoppers switch with tabs at the top, common in fashion). Default from the industry (Fashion: one per category; Grocery: one for everyone); saved on the client and served in `/v1/home` (contract updated)
- [x] Tests: choice saved and served, default per industry, phone preview data

**8.8 Home screen editor: one Home or tabs, and an easier builder `[Portal]` `[API]`** — Ali, 19 Dec; needs 8.5, 8.7; app side M8.1
- [x] The editor follows the 8.7 choice: one Home shows no tab bar; per-category shows one tab per top-level category (named after the category, not Shopify collection handles like "Automated Collection" or "Hydrogen"), each with a status badge
- [x] Switching later (from the editor, with a clear dialog): **tabs → one Home** asks which tab to keep as the Home; the others are kept as drafts (not deleted) and come back if the client switches again. **One Home → tabs** asks, per new tab, "Copy your current Home" or "Start from the template"; nothing is published until the client publishes
- [x] Builder: sections as compact rows (icon, name, one-line summary, visibility eye, drag handle) in the left panel; Add section opens a gallery with a small picture of each section type, grouped (Banners, Products, Categories, Text); editing a section opens its fields in place; the phone (8.5) shows the whole Home and scrolls to the section being edited; schedule ("Preview at") is a small control under the phone (8.5)
- [x] Empty state: a new tab offers "Start from template" or "Add your first section", never a blank page
- [x] Tests: switch both ways keeps drafts, copy vs template, publish per tab, section add/reorder/hide

**8.9 Welcome screens and landing pages on the new layout `[Portal]`** — Ali, 19 Dec; needs 8.5
- [x] Welcome screens: layout cards compact (smaller, one row), fields grouped per slide in collapsible panels, slides sortable by drag, the fixed phone (8.5) shows the slide being edited (6.15) and is never cut off
- [x] Landing pages: same layout; page settings (title, link, dates) in one compact panel at the top; sections editable and sortable as in 8.8; the phone shows the real page with the client's products, not grey placeholders when products exist

**8.16 Portal previews follow the app (from M8.8) `[Portal]`** — 19 Dec; needs 8.9, M8.8
- [x] Welcome preview gets a Grocery variant: 48 pt pill button and Skip in the theme's button text style (14/800); CSS variable for the button token size
- [x] Landing preview, Grocery: banner button 40 pt pill with `lg` side padding and the button style; chips on `surface` colour, label size (12) weight 400; grid without block padding. Both themes: chip rows 52 pt
- [x] Landing preview, Fashion product card: brand first (body+2, 500) then name (label, 300) when brands show, name only (2 lines) otherwise; compare-at price caption−1 (10, 600, muted) and price at label size in the price weight; "% off" pill at the bottom centre of the picture; iOS back chevron note
- [x] Tests and screenshots per theme compared with the app goldens (test/goldens/welcome, test/goldens/screens/landing_*)
- [x] Grocery product card and Grocery category/brand tiles drawn like the app in every shared preview (landing, Home, Branding)

**8.10 Push notifications and in-app messages made friendly `[Portal]` `[API]`** — Ali, 19 Dec; needs 8.5; pulls in B6
- [x] Push: audience as clear choices (Everyone, Shoppers signed in, One customer, by language) with an estimated device count; title and message with character counters; "When tapped, open" as a picker (product, collection, category, landing page, screen, web link) that writes `data.link` — the Custom Data JSON field is removed for clients (staff keep an advanced field); Send now or Schedule; Send a test to my device
- [x] Push preview on the fixed phone: iOS lock-screen banner and Android notification, switchable; sent history with delivered/opened counts where Firebase gives them
- [x] In-app messages: plain page title "In-app messages", type cards with a short explanation each (Top banner, Pop-up, Bottom sheet, Full screen), fields in the order they show, image crop at the right ratio, button with "When tapped, open" picker (same as push), audience and dates, preview with the client's branding (not the default purple)
- [x] Tests for link picker payloads, audience counts, schedule

**8.11 Analytics `[Portal]` `[API]`** — Ali, 19 Dec; app side M8.2
- [x] Best practice for apps: **Google Analytics 4 through Firebase Analytics**, using the client's Firebase project already set up for push (3.20). An Analytics section (Setup checklist, before-publish) with on/off, a guide to link the Firebase project to a GA4 property, and the GA4 property id shown for reference
- [x] Spec for the app's GA4 e-commerce events (the app logs them in M8.2): (view_item_list, view_item, add_to_cart, begin_checkout, add_payment_info, purchase, search, login, sign_up) with currency and value; the setting is exported for the build (B27) and served in the app config
- [ ] Optional Meta Pixel / TikTok events → backlog B31 (needs the iOS tracking prompt)

**8.12 Google and Apple sign-in, the store's own or ours `[Portal]` `[API]`** — Ali, 19 Dec; app side M8.3
Ali: use the store's social sign-in when the store has it; when it doesn't, the app offers Google and Apple sign-in itself.
- [x] Feasibility note first (card-notes, short): shoppers today use classic Shopify customer accounts through the Storefront API (2.4). (1) **Store has Shopify's new customer accounts** with social sign-in turned on (Settings > Customer accounts > Authentication: Google, Facebook, Apple, Shop): the app signs in through the **Customer Account API** (OAuth with PKCE in a secure browser sheet), which shows exactly the store's own sign-in options. (2) **Store has no social sign-in** (or classic accounts): the app shows its own Google and Apple buttons; our API verifies the token and finds or creates the Shopify customer by verified email, then signs them in the same way as email login. Check and record whether Shopify is retiring the Storefront API customer mutations, and whether path (1) should become the default for all stores
- [x] Detection: on Connect store and on a nightly check, read whether the store uses new customer accounts (and which sign-in options it offers where the API exposes it); the portal shows "Your store's sign-in" (read-only) or our "Sign-in options" form
- [x] "Sign-in options" (path 2): turn on Google and/or Apple and enter the ids (Google iOS/Android/web client ids; Apple Services ID, Team ID, Key ID and .p8 key, stored encrypted), each with a step-by-step guide. App Store rule: if Google sign-in is on, Sign in with Apple must be on for iOS (enforced)
- [x] API: `POST /v1/customer/social-login` (path 2) verifies the token server-side (Google and Apple JWKS, audience, expiry), handles Apple private-relay emails and names sent only on first sign-in, links or creates the Shopify customer and returns the normal customer session; path 1 endpoints exchange the Customer Account API code and refresh tokens. Both sessions work for cart, orders, wishlist and checkout (8.13)
- [x] Tests with faked providers: new and existing customer, unverified email refused, wrong audience refused, refresh, store switching between paths

**8.13 Shopify checkout in the app as an option `[Portal]` `[API]`** — Ali, 19 Dec; app side M8.4
Ali: some clients want their own Shopify checkout in a web view; the shopper must not sign in again, and we must still track it.
- [ ] Feasibility (checked 19 Dec): carts are already real Shopify carts created with the signed-in shopper's token (`cartCreate` with buyer identity), so each cart has a Shopify `checkoutUrl` that opens signed in, with email and addresses filled in. Shopify's **Checkout Kit** shows it in-app (Flutter plugin `checkout_sheet_kit_flutter`, young: 0.0.x; fallback a thin native wrapper of the official iOS/Android kits). Signed-in checkout with the new Customer Account API needs its token on the cart (8.12 path 1); classic tokens: verify. Record limits (expired checkout URLs, store credit, vaulted cards) in card-notes
- [ ] Per-client setting "Checkout": **In-app checkout** (our payment providers, today) or **Your Shopify checkout** (Shopify's own payment settings, discounts, shipping). Shown in the Setup checklist instead of the payment provider step when chosen
- [ ] API: `POST /v1/checkout/shopify` refreshes the cart's buyer identity (token, country, language) and returns a fresh `checkoutUrl`; cart attributes `yottocode_app`, `yottocode_cart_id` and the device are set so the order can be matched
- [ ] Tracking: Shopify `orders/create` webhook matches the order by those attributes, records it as an app order (same dashboards as in-app checkout: Cart & checkout insights, revenue), clears the app cart and sends the purchase to analytics server-side (GA4 Measurement Protocol, 8.11); the app also reports Checkout Kit's started / completed / cancelled events
- [ ] Tests: URL with buyer identity, webhook match and dedupe, order counted once, cart cleared
- [ ] (from 8.12 QA) `checkoutUrl` takes the cart from the device's cart lookup (`deviceCart`), never from an app-supplied `cart_id`; refresh buyerIdentity right before handing out the URL

**8.14 Wishlist `[API]` `[Portal]`** — Ali, 19 Dec
- [ ] Shopify has no built-in wishlist; stores use apps (Swym Wishlist Plus is the most used; its REST API is on Premium plans only). We already have our own wishlist (`WishlistItem`, `/v1/customer/wishlist`): it stays the default and works for every store
- [ ] Optional sync for stores that use Swym Wishlist Plus: the client enters their Swym API key in Integrations; app wishlist changes are written to Swym and Swym items are read in, so the web store and the app show the same list. Other wishlist apps → backlog when a client asks
- [ ] Guest wishlist kept on the device and merged into the account on sign-in; the wishlist feeds 8.15 (back in stock, price drop)
- [ ] Tests: sync both ways with Swym faked, merge on sign-in, Swym down doesn't break the app wishlist

**8.15 Automated push notifications `[Portal]` `[API]`** — Ali, 19 Dec; app side M8.5; included in every plan
- [ ] An "Automations" page under Marketing: ready-made automations the client turns on, each with its delay, message per language (with the shopper's name, product name and image), tap destination and an on/off switch: **Abandoned cart** (e.g. 1 hour and 24 hours after the last change, stops when the cart is ordered), **Browse abandonment** (viewed a product, didn't add it), **Inactive shoppers** (not opened the app for 14 / 30 days), **Back in stock** and **Price drop** on wishlist items (8.14), **Welcome** (first open, after sign-up), **Order updates** if not already sent
- [ ] Sent through each client's Firebase project (FCM, as 3.20) by our scheduler from our own data (carts, checkout events, devices, wishlist, app opens); rules: quiet hours in the client's time zone, at most N automated pushes per shopper per day/week, opted-out shoppers skipped, one send per trigger
- [ ] Results per automation: sent, opened, orders and revenue within 3 days after the tap
- [ ] Included in every plan (Ali, 19 Dec): every client sees Automations and switches each one on; the "Advanced push notifications" on-request add-on is no longer offered for this (remove or reword it where it appears: sign-up page, Extras, PlansSeeder, pricing copy)
- [ ] Tests for every trigger, quiet hours, frequency cap, cancel on order

**8.17 Compact section editing `[Portal]`** — Ali, 19 Dec (screenshot: the Schedule box and fields inside a section are still too big)
- [x] Inside every section (Home, landing pages, presets), the schedule is one compact line ("Shown: always · Change") that opens two small date fields inline; the long help paragraph becomes a one-line hint ("Times in Dubai (GMT+4)"); no boxed fieldset
- [x] The "Show on the home screen" toggle inside the section is removed (the row's eye already does it), or reduced to the eye only, with one source of truth
- [x] Section fields use the compact size from 8.5 (smaller labels, inputs and gaps); repeaters inside sections (messages, slides, banners) are compact rows like the section rows (title, delete, open), one open at a time
- [x] Tests: schedule still saved/published the same; visibility toggled from the row only; screenshots before/after at 1440

### Phase M8 · App follows the new setup `[Mobile]`
Same rule as above: no shopper-facing portal change ships without the app showing it. Map: 8.4/8.6 → served theme and Home (already read by the app, check goldens); 8.7/8.8 → M8.1; 8.10 → M8.6; 8.11 → M8.2; 8.12 → M8.3; 8.13 → M8.4; 8.14 → M8.7; 8.15 → M8.5; 8.9 → M8.8.

**M8.1 One Home or tabs** — needs 8.8
- [x] The app reads the Home layout from `/v1/home` (contract synced): one Home shows no top tab bar; per-category shows the tabs in the client's order; goldens for both
- [x] A missing or unknown `home_layout` value falls back to one Home (log a warning) instead of a FormatException that blanks Home (from 8.7 QA); contract test updated. Decide and draw the Grocery + tabs design (tabs under Grocery's search bar) and match the portal preview

**M8.2 Analytics events** — needs 8.11
- [x] Firebase Analytics added; the GA4 e-commerce events from 8.11 logged with the right parameters; off when the client turns analytics off; debug view check documented

**M8.3 Google and Apple sign-in** — needs 8.12
- [x] Store with Shopify social sign-in: "Sign in" opens the store's Customer Account API login in a secure browser sheet and returns signed in. Store without: Sign in with Apple and Google buttons on the sign-in and sign-up screens (Apple's button rules followed), token sent to `/v1/customer/social-login`; build config gets the client ids and the iOS "Sign in with Apple" capability

**M8.4 Shopify checkout in the app** — needs 8.13
- [ ] When the client uses Shopify checkout, Checkout opens Shopify's checkout in Checkout Kit, already signed in, with the cart; preload when the bag opens; completed → thank-you screen and cart cleared; cancelled → back to the bag; events sent to analytics. In-app checkout clients are unchanged

**M8.5 Events for automations** — needs 8.15
- [ ] The app reports app opens, product views and push opens to the API (batched, offline-safe) so 8.15 can find browse abandonment and inactive shoppers; push taps open the automation's destination (abandoned cart → bag, back in stock / price drop → product, inactive → Home or chosen page)
- [ ] Shoppers can turn marketing pushes off in the app's settings (sent to the API; 8.15 skips them); order updates stay on

**M8.6 Push and in-app message destinations** — needs 8.10
- [x] Every "When tapped, open" destination from 8.10's picker opens the right screen from a push (closed, background, foreground) and from an in-app message button: product, collection, category, landing page, app screen, web link; unknown types open Home, never crash (contract synced)
- [x] In-app messages (top banner, pop-up, bottom sheet, full screen) use the client's branding (colours, fonts, radius) exactly as the 8.10 preview shows; goldens per type

**M8.7 Wishlist on the device and in sync** — needs 8.14
- [ ] Guests can save items (kept on the device); on sign-in they are merged into the account wishlist; the wishlist shows the same items as the web store when the client uses Swym (through our API, no Swym SDK in the app)

**M8.8 Welcome screens and landing pages match the editor** — needs 8.9
- [x] Any field, order or layout change from 8.9 (sortable slides, landing page sections) is read and shown by the app; goldens compared with the portal preview for each welcome layout and a landing page

---

## Week 9 (Ali, 19 Dec: countries and currencies from the store, French/Spanish/Italian, country targeting)

### Phase 9 · Countries, currencies and languages `[Portal & API]`

**9.1 Countries and currencies from the store `[API]` `[Portal]`** — app side M9.1
- [x] Read the store's Shopify Markets through the commerce layer (Storefront `localization { availableCountries { isoCode name currency { isoCode symbol } } }`), cached and refreshed on connect and nightly like the sign-in check; stored per client with the store's default country
- [x] `GET /v1/catalog/countries` (contract): code, name in the shopper's language, currency code + symbol, flag, default; the client picks which of the store's countries the app offers and the default on a portal page (Store details > Countries); a country outside the store's markets is refused by `X-Country` resolution (falls back to the default, as unknown countries do today)
- [x] Payment methods follow the currency: each PSP's supported currencies live in `PaymentGatewayType` (single source); `/v1/checkout` payment options and the app config only offer a provider for the chosen country's currency; a session created in an unsupported currency is refused with a clear error
- [x] Tests: markets read and stored, country list and default served, unknown/unoffered country falls back, provider hidden per currency, contract fixtures

**9.2 Languages the client allows `[Portal]` `[API]`** — app side M9.2
- [x] Supported app languages become English, Arabic, French, Spanish and Italian (config `yottocode.supported_languages`, staff-only list of what the app can show)
- [x] A client page "Languages" (Settings, owner/admin): the store's published languages that the app supports, each with an on/off switch, plus the default language; replaces staff-only editing on the Client form (staff keep it); turning a language off keeps its content but stops offering it; at least one language and the default always on
- [x] Every portal text field already keyed by language follows the allowed set (banners, welcome, landing pages, push, in-app, category names); the editor tabs and the phone preview's language switch show only allowed languages; RTL only for Arabic
- [x] `/v1/catalog/languages` serves only allowed languages; tests for allow/disallow, default, content kept when a language is turned off

**9.3 Country targeting for content `[Portal]` `[API]`** — app side M9.3
- [x] Home sections, landing pages, welcome screens, in-app messages and push can be limited to some countries ("All countries" by default) with a compact country picker from 9.1's list; stored per item, validated against the client's offered countries
- [x] Served content follows `X-Country`: `/v1/home` drops sections not for the shopper's country, landing pages and in-app messages likewise; push "By country" audience uses the device's country (device registration gains optional `country`, contract)
- [x] Phone previews get a country switch next to the language switch so the client sees each country's Home
- [x] Tests: targeting stored, served per country, push audience counts per country, default all countries; contract fixtures

**9.4 Editing in several languages `[Portal]` `[API]`** — Ali, 19 Dec; needs 9.2; app side M9.4
- [x] An "Editing: English | العربية | Français | …" switch at the top of every editor (Home, landing pages, welcome screens, in-app messages, push, category names): the form shows only that language's text inputs (LocalizedTextInput follows the switch instead of showing every language side by side); the phone preview follows the same language; the default language is marked and stays required
- [x] Missing translations are visible: each language tab shows "N missing", section and list rows show a dot when text is missing in the language being edited; "Copy from <default>" fills that language's empty fields from the default language as a starting point
- [x] Pictures per language (optional) on banner and promo pictures: "Use a different picture for <language>"; without one the default picture is used; stored additively in the section/landing/welcome/in-app contracts (contract-keeper, backward compatible)
- [x] Tests: switch shows one language's inputs and saves all languages unchanged, missing counts, copy from default, per-language picture saved and served with the default as fallback

**9.5 Payment providers per country `[Portal]` `[API]`** — Ali, 19 Dec ("each merchant is responsible for his setup"); needs 9.1, after 9.3
- [x] Each payment provider gets "Show in": All countries (default) / Only these countries / All except, picked from the client's offered countries (9.1); stored per gateway
- [x] `/v1/payment-settings` (and wallets, which follow their provider) only list providers allowed in the shopper's country; checkout session, wallet-pay and Tamara initialize refuse a provider not allowed there (422, clear code in the existing error contracts)
- [x] The PSP currency lists (9.1) become advice only: no automatic hiding by currency; the portal warns when a provider is shown in a country whose currency it usually doesn't support ("Tabby usually doesn't support EUR — check your Tabby account"); PayPal is no longer hidden for AED/SAR
- [x] Tests: show-in modes, serving per country, refusals, warning shown not blocking; existing 9.1 currency tests updated to the new rule

### Phase M9 · App follows `[Mobile]`

**M9.1 Countries from the store** — needs 9.1
- [x] The app's country list comes from `/v1/catalog/countries` (no hard-coded countries); the country picker shows the store's countries with currency; switching keeps today's behaviour (bag cleared with the existing confirm); prices and currency formatting follow the served currency; payment methods follow what the server offers; goldens for the picker

**M9.2 French, Spanish and Italian** — needs 9.2
- [x] App strings translated to French, Spanish and Italian (all of app_localizations), locale formatting (dates, numbers, currency) per language; the language picker shows only the client's allowed languages from `/v1/catalog/languages`; device registration sends the language (as M8.6); goldens for key screens in fr/es/it

**M9.4 Pictures per language** — needs 9.4
- [x] The app picks a section's, landing page's, welcome slide's and in-app message's picture for the shopper's language, falling back to the default picture (contract synced); goldens in two languages

**M9.5 Payment providers per country** — needs 9.5
- [x] The app shows payment methods exactly as `/v1/payment-settings` lists them for the shopper's country, refreshes them on country change, and shows the new "not available in this country" refusal as a friendly message (contract synced)

**M9.3 Country targeting** — needs 9.3
- [x] Device registration sends the shopper's country and re-registers on country change; content refreshes on country change (Home, landing pages, in-app messages); tests

## Week 10 (Ali, 20 Dec: management demo — submit for build, submission tracking, messages, Stripe and PayPal for shoppers)

### Phase 10 · Submit, track and talk `[Portal & API]`

**10.1 Smaller logos + /subscriptions layout `[Portal]`** — Ali, 20 Dec
- [x] Panel logo smaller (brandLogoHeight 2rem → 1.5rem, light and dark); the logo on /subscriptions, /subscriptions payment and success pages smaller (h-8 → about 22 px)
- [x] /subscriptions: plans side by side on the left, the sign-up panel on the right and sticky so it stays in view; stacks (plans, then sign-up) on phones; `?plan=` / `&billing=` preselection unchanged; test the preselection still works

**10.2 App store accounts step `[Portal]` `[API]`** — Ali, 20 Dec ("a missing step on the dashboard: I have invited YottoCode")
- [x] New Setup step "App store accounts" (after Firebase): Apple Developer and Google Play Console, each with its own status; short guides (enroll, D-U-N-S for companies, organization account not personal, invite YottoCode with the role we need) linked like the Firebase guide; an "I've invited YottoCode" button per store (as `markFirebaseInvited`), stored with the date
- [x] Staff confirm "Invite accepted" per store on the Client form (or set back to "not received" with a reason); the step is Done only when both are accepted; staff get a notice when a client marks an invite sent; it counts towards readiness (SetupChecklist); tests

**10.3 "Submit my app" `[Portal]` `[API]`** — needs 10.2
- [x] A "Submit my app" button at the top of Setup and on the Overview: disabled with "N steps left: …" until every Setup step is done; the server checks again on click; a confirmation says what happens next. Replaces the automatic Setting up → Ready to publish move (PublishChecklist promote): the client submits instead
- [x] A `app_submissions` record (client, who, when, platforms) and status Submitted; staff get the admin bell notification + email; the client gets an email; a second submit while one is open is refused; pages whose changes need a new build (app name, icon, splash, Firebase, sign-in) say so once the app is submitted or live; tests

**10.4 Submission tracking per platform `[Portal]` `[API]`** — needs 10.3; Ali, 20 Dec: client approves the test build
- [x] A status per platform (iOS, Android), replacing the single AppStatus: Setting up → Submitted to YottoCode → In review by YottoCode → Building → Test version ready (TestFlight / Play internal test link) → Approved by you → Submitted to App Store / Google Play → In store review → Live; side states Needs your action (reason) and Rejected by Apple/Google (store's reason in plain words + what we do next). Existing statuses migrated
- [x] Staff move each platform from the Client page with a note (and the test link where it applies); a "Start build" action (manual now) and a "Run build workflow" button shown disabled until build automation exists (B27); every change is a timeline entry (date, note, who) and emails the owner (queued, client's language)
- [x] The client sees both platforms' timelines on the Overview; "Approve test version" / "Report a problem" buttons when a test version is ready; approving notifies staff; tests

**10.5 Staff apps dashboard + notifications `[Portal]`** — needs 10.4
- [x] Staff dashboard: count tiles per state (setting up, submitted, in review, building, testing, in store review, live, needs action, rejected) and a clients table: setup %, missing steps, each platform's state, days in the current state, last activity; "Stuck more than 7 days" filter; rows open the client
- [x] Admin bell (database notifications) for new submissions, store invites sent, test approvals/problems, client replies (10.6) and apps stuck more than 7 days (daily scheduled check, once per app per state); tests

**10.6 Messages and information requests `[Portal]` `[API]`** — needs 10.4
- [x] A Messages page per client (client portal, and a tab on the client for staff): a thread of messages with attachments (images/PDF, size-limited, private storage); unread counts on both sides; email to the other side on a new message (batched, not one per message)
- [x] Staff can send a request ("Upload a 1024 px icon", a question) that needs a text answer or a file; an open request sets the platform state to Needs your action with the request as the reason; answering it closes it and notifies staff; tests (access per client, attachments private, unread, request open/close)

**10.7 Stripe for shoppers (server) `[API]` `[Portal]`** — Ali, 20 Dec; app side M10.1
- [x] Stripe becomes addable again: "Test connection" (one read call with the saved secret key), Test Mode keys, Show in countries (9.5) and currency advice (9.1)
- [x] Checkout session creates a PaymentIntent (amount from the session, idempotent per session) and returns the client secret + publishable key; confirm/record-payment verify with Stripe (status, amount, currency vs the session, as 3.12); a Stripe webhook (`payment_intent.succeeded` / `payment_failed`, signature checked, outside the tenant middleware, tenant from metadata) settles sessions the app never confirmed; reconciler covers it; Apple Pay / Google Pay through Stripe; contracts + OpenAPI; tests with faked Stripe answers

**10.8 PayPal for shoppers (server) `[API]` `[Portal]`** — Ali, 20 Dec; app side M10.2
- [x] PayPal becomes addable again: "Test connection" (OAuth token with the saved client id/secret), Test Mode (sandbox), Show in countries and currency advice
- [x] Checkout session creates a PayPal order (Orders v2, amount from the session, request id per session) and returns its approval link; after approval the server captures and verifies amount + currency; webhook (`PAYMENT.CAPTURE.COMPLETED` / `DENIED`, verified with PayPal's verify-webhook-signature, outside the tenant middleware) settles orders the app never confirmed; reconciler; contracts + OpenAPI; tests with faked PayPal answers

**10.9 Store listing (optional) `[Portal]` `[API]`** — Ali, 20 Dec: optional, never blocks; the client submits to YottoCode and YottoCode publishes to the stores, filling in anything the client leaves empty; replaces the portal part of B28
- [x] An optional "Store listing" section on Setup (shown as Optional, never counted in steps left or readiness, never blocks "Submit my app") and its own page: app name on the stores, subtitle, short and full description per allowed language, keywords, category, support email/URL, privacy policy URL, marketing URL; optional assets (screenshots per device size, Play feature graphic) checked on upload and stored privately; a few plain questions (does the app collect personal data beyond sign-in and orders, any age restrictions); prefilled where we can (app name, support email, store languages); saved per client with "last updated"
- [x] Staff see it on the client (read-only summary + download of the assets and an export of the text per store, ready to paste or for fastlane later); a staff bell when a client fills or changes it after submitting; tests (optional never blocks, access per client, validation and limits, export)

**10.10 Staff choose which Setup steps are required `[Portal]`** — Ali, 20 Dec: "skip payments for now" so the submit flow can be tested without a payment provider; staff decide which steps block "Submit my app"
- [x] A staff-only "Setup rules" page: each before-publish step (Payments, Firebase, App store accounts, Analytics, Sign-in, Home screen) set Required or Optional, with a line on what the build or store review loses when it is skipped; the five first steps stay required (the portal and the build need them); every change saved with who and when; default: all required (today's behaviour)
- [x] An Optional step shows on the client's Setup as "Optional", is left out of steps left, the progress count and readiness, never blocks "Submit my app" and never locks anything; staff Apps board and Client page read the same rule; tests (optional step doesn't block submit, required again blocks, client can't change it); `documentation/APP_BUILD_REQUIREMENTS.md` lists what each step feeds into the build

**10.11 "Your app" tracking page `[Portal]`** — Ali, 20 Dec (after the first real submission): a separate page with a timeline, designed for the client's experience; the Overview keeps a short summary
- [x] A client page "Your app" (sidebar, right under Overview, with a dot when the client has something to do): a plain headline of where the app is and whose turn it is ("We're reviewing your app · nothing for you to do, we'll email you" / "Your turn: try the test version"); one vertical timeline of the nine steps in three phases (Preparing · Building and testing · Publishing): done steps with date and who, the current step opened up (what is happening, what comes next, usual time, the action if it is the client's turn: test link + Approve / Report a problem, the reason and a reply for Needs your action, the store's reason and what we do next for Rejected), upcoming steps muted with one line; iOS and Android shown as one timeline while they are at the same step and as two tabs (each with its status) once they differ; a side panel with open requests, "Message us", the account guides and the optional Store listing; "Full history" (every change with its note) collapsed at the bottom; light/dark, phone width, RTL (en/ar words in lang/*/app_status.php)
- [x] The Overview "Your app" card becomes a short summary per platform (or one row for both): status, a step bar (step x of 9), the next line and whose turn it is, any action the client must take, and "Track your app" to the page; the long pill rows and per-platform timelines leave the Overview; status emails link to the page; tests (same step → one timeline, different → tabs, actions only for owner/admin at Test version ready, side states, staff can't see client page actions, links)

**10.12 Setup closed after submitting; YottoCode reopens what it needs `[Portal]`** — Ali, 20 Dec: "once submitted the steps should be closed for editing unless the YottoCode admin requested a change or info, then it should reopen; the customer shouldn't be able to change anything after submission because it will affect the build"; and the sidebar grouping
- [ ] From "Submit my app" on, every Setup step is closed: Setup shows each step as "Sent to YottoCode" with no edit buttons, and the pages behind them (store reconnect, template change, Branding, Store details and categories, Payments, Firebase and store-account buttons, Analytics, Sign-in options) open read-only with a banner; saves are refused on the server too (Livewire actions, form posts, the wizard's template step, Shopify reconnect to a different store). The Home screen editor, welcome screens, landing pages and push stay editable: they are content served live, not part of the build. After Live the build steps (store, template, branding, sign-in, analytics, Firebase, store accounts) stay closed; categories, store details and payments open again. A locked step offers "Ask for a change", which opens a message to YottoCode with the step named
- [ ] Staff reopen steps: on an information request (card 10.6) and on "Needs your action" they tick which Setup steps the client may change; those steps (and their pages) open for that client only, marked "Reopened by YottoCode: <reason>"; when the client answers the request (or presses "Send changes to YottoCode" on Setup) they close again and staff get a bell listing what changed; staff can also close them from the Client page; every reopen/close is in the app's history; tests (closed after submit on every page and action, content pages stay open, reopen only the ticked steps for that client, close on answer, after-Live split, staff never locked)
- [ ] Sidebar: Overview and Messages at the top; a "Your app" group first, holding Setup (its ring until submitted), Progress (the tracking page from 10.11, keeping its dot) and Store listing (moved from Settings); the page title stays "Your app"; tests for the order

### Phase M10 · App follows `[Mobile]`

**M10.1 Stripe in the app** — needs 10.7
- [x] Stripe Payment Sheet (flutter_stripe) with the session's client secret, Apple Pay and Google Pay inside the sheet; then confirm with the server as other providers; cancel/decline handled with the existing messages; contract synced; tests + goldens of the payment choice

**M10.2 PayPal in the app** — needs 10.8
- [x] PayPal approval page in a secure in-app browser session (as store sign-in), return via the app's callback scheme, then confirm with the server; cancel handled; contract synced; tests


---

## Backlog (after week 3)

| Card | Track | Contents |
|---|---|---|
| B1 Campaigns | Portal + Mobile | Scheduling (start/end), landing pages + deep links, schedule calendar, push link picker, version restore |
| B2 Arabic editing & insights | Portal | AR/EN side-by-side editing, banner tap tracking, content performance, View as client |
| B3 More commerce platforms 🔑 order | API | WooCommerce, BigCommerce, Adobe Commerce, OpenCart adapters |
| B6 Push link picker + Arabic push | Portal + API | Send push page builds `data.link = {type, value}` (product/collection/category/brand/url/order/screen) with a picker instead of free-form JSON; push-link schema in `contracts/`; Arabic headings/messages in OneSignalService. |
| B5, B8, B9, B10, B11 | — | Moved into Week 3 (Ali, 26 Nov): B11 → 3.6, B5 → 3.7 + M3.5, B9 → 3.8, B10 → 3.9 + M3.6, B8 → 3.10 + M3.7 |
| B13 → 3.13 Remove old wallet endpoints | API | After 3.6 + M3.6: delete `/v1/payments/tap/apple-pay`, `/v1/payments/aps/apple-pay`, `/aps/apple-pay/session` (no lock, no one-payment rule, Tap records the transaction after charging); replace 3.9 `UNCLEAR_MESSAGES` with 3.6 `isSystemError()`, use 3.6 `recordPaid()` in WalletPaymentService; a declined/abandoned Tap callback for a 3DS wallet attempt fails the attempt, not the session; `checkout:expire-sessions` settles `outcome_unknown` wallet attempts; an unexpected exception after the PSP call keeps the attempt pending, not failed; call Tamara `POST /orders/{id}/authorise` after an `approved` notification/confirm (today never called, so approved orders can lapse); retire `/v1/payments/aps/initialize` (hosted page, returns `access_code`; the app doesn't call it) or drop its top-level `access_code` |
| B14 → 3.15 Push hardening | API + Portal | Search the store's whole customer list for one-customer push (CommerceProvider customer search; Shopify `read_customers`); stop re-registering a device without proof of ownership from unlinking it; `device_tokens.push_token` unique per client instead of global |
| B15 → 3.12 Paid amount matches the checkout | API | `verifyPayment()` for Tabby, Tamara, Tap and APS returns amount + currency (APS minor units, others decimal; confirm APS CHECK_STATUS fields in sandbox); confirm, record-payment, webhooks and the reconciler compare it to the session total and flag + alert on a mismatch instead of placing the order. Today a session is paid on PSP status alone |
| B16 → M3.10 (+ 3.12) App checkout follow-ups | Mobile | Handle 409 `order_with_store` from confirm ("payment received, the store is completing your order"; no retry, no new charge). M3.6 LOWs: same person with a new cart id (guest → customer sign-in, country switch) confirms the kept wallet session before the new charge, without resetting the new cart; an unclear 3DS-closed attempt isn't shown as "being confirmed"; `retryPending` clears `WalletRetryStore.current`. Server: clear the `mark_paid_failed` flag when the session reaches `order_created` |
| B12 → 3.14 Shopify compliance + webhook setup | API | Mandatory Shopify compliance webhooks (customers/data_request, customers/redact, shop/redact); register webhook subscriptions in code on connect; per-client app secrets if clients use custom apps; `TapService::createRefund` hard-codes SAR |
| B17 → 3.16 + M3.11 Payment and push follow-ups | API + Mobile | Moved into Week 3 (Ali, 27 Nov). The `contracts/devices/v1` sync was done when 3.15 was merged |
| B18 → 4.1 + M4.3 Payment and sign-out follow-ups (from 3.16 + M3.11 QA) | API + Mobile | Alert staff when a second provider's payment is recorded paid on an already-paid session (run the paid-elsewhere check on every `recordPaid`, not only after Tamara authorise); log/alert when a Tamara approval is dropped on an `amount_mismatch` session; confirm 402 OpenAPI text: "the server still places the order" except Tamara; make APS `sha_response_phrase` optional (unused since the callback was removed); app: re-check the sign-out counter after the `saveSession` write in `_renew` and hand a late token to `PendingServerLogouts` |
| B19 → 4.2 Payment "Test connection" button | Portal + API | On each payment provider in the portal, a "Test connection" button sends one call to the provider with the saved keys (sandbox or live, per Test Mode) and shows OK or the provider's error (wrong key, wrong environment, inactive account). No payment is made. Covers Tabby, Tamara, Tap, Amazon Payment Services. Replaces our manual key check before building a client's app |
| B20 → 5.2 Payment "Test payment" button | Portal + API | After B19. In Test Mode only: a "Test payment" button creates a small sandbox payment through the provider's hosted payment page, opens it for staff to pay with the provider's test card, then shows that the payment and its webhook/confirmation came back. Tests the server side only (not the app's payment screen or Apple Pay); one hosted-page flow per provider |
| B21 → 5.5 Setup guides in the portal | Portal | Short written guides with screenshots, linked next to the form they explain: each payment provider (where to find the keys in Tabby, Tamara, Tap, Amazon Payment Services and which portal field each goes in; for Apple Pay, how to get the provider's certificate request file to us), the home screen editor, opening Apple and Google developer accounts (incl. D-U-N-S), inviting YottoCode as Admin in Apple Developer / App Store Connect and Google Play Console (organization account, not personal), and creating a Firebase project (or using an existing one) and adding YottoCode as Owner. Help text on the onboarding Shopify step for common issues (products not published to the app's sales channel). Videos later |
| B22 → 5.3 App status on the dashboard + emails | Portal + API | A status section on the client's dashboard for their app: Setting up → Ready to publish → Building → In review → Needs your action (rejection reason in plain words) → Live. Staff move the status (later automated from the build/store tools); the client gets an email on every change |
| B23 → 5.4 "Ready to publish" checklist | Portal | Client dashboard checklist of what is done and missing before we build: Shopify connected, a payment provider passing "Test connection" (B19), home screen published, branding and store details filled in, store listing filled in, Apple and Google accounts with YottoCode invited. All ticked → status "Ready to publish" (B22) |
| B24 Launch infrastructure | Ops + API | Before the first live client: Redis for cache, queue and locks (today `.env.example` uses the database for all three); uploaded images on shared file storage (point the `public` disk at Cloudflare R2) so a second server sees them; queue workers able to run on their own server; scheduled tasks `onOneServer()`; Laravel Forge on DigitalOcean (Frankfurt) for servers, deploys to every server from `release`, queue workers and scheduler, replacing the single-server SSH `git reset` in `.github/workflows/deploy.yml`; Premium AMD droplets; load balancer from the second app server. Dedicated-server option for a client: same code on their own app server(s) via the per-build `YOTTOCODE_API_BASE_URL` (shared DB), or a fully separate install (own DB, e.g. AWS in KSA/UAE) |
| B25 Own API address per client | Ops + Mobile + API | Every client's app is built with its own API host, `<client>.api.yottocode.com` (build script default for `api_base_url`), all pointing at the shared servers via a Cloudflare wildcard record and certificate. Moving one client to a dedicated server is then one DNS change, with no app release. Tenant stays resolved by `X-App-Key`, so no routing code; check trusted hosts, storage URLs and Shopify/PSP webhook URLs still work |
| B26 Firebase setup command | Ops + API | The client creates the Firebase project in their own Google account (or reuses an existing one, keeping the existing app registration if the bundle id matches) and adds us as Owner; fallback: we create it and make the client owner. Artisan command that, through the Firebase Management API (our Google Cloud service account invited on their project), adds the iOS and Android apps with the client's bundle ids, downloads `GoogleService-Info.plist` / `google-services.json` and saves them on the client (Firebase section), ready for `client:firebase-files`. The Apple push key stays manual (no Apple API). Cuts setup step 2 from 0.5 h to 0.25 h |
| B27 Build from the portal | Ops + Mobile + API | Ali, 19 Dec: later. A build export (artisan command or staff API) that collects everything the build needs from the portal in one go (app name, bundle ids, icon, splash, theme design values, Firebase files, analytics and sign-in settings from 8.11/8.12, `app_key`, API address), then fastlane builds and signs. One command that reads the client's app name, icon, colours, bundle id, `app_key` and API address from the portal, writes `clients/<client>.json` and runs `scripts/build_client.sh` to build and sign both apps (signing via fastlane match or the client's certificates). Cuts setup step 3 from 1 h to 0.25 h |
| B28 Store listing page + screenshots | Portal + Mobile | Portal part moved to 10.9 (optional, non-blocking, Ali 20 Dec). Left here: automatic screenshots from the app and the shared privacy/age-rating template. "Store listing" page on the client: app name, subtitle, description per language, keywords, support and privacy URLs, icon. Privacy and age-rating answers saved once as a template for all clients. Screenshots taken automatically from the app (integration-test screenshots per device size). Cuts setup step 4 from 1.5 h to 0.5 h |
| B29 One-command store upload | Ops | fastlane `deliver` (App Store) and `supply` (Google Play) upload the build, listing and screenshots from B28 and submit for review, using an App Store Connect API key and a Play service account created in the client's accounts after they invite us. Cuts setup step 5 from 1.5 h to 1 h |
| B30 Test checklist + app tests on every build | Mobile + QA | A fixed real-phone checklist (browse, sign in, one test order, a push, Arabic) and automated app tests run on every client build. Cuts setup step 6 from 1 h to 0.5 h |
| B31 Ad pixels | Mobile + Portal | Meta and TikTok app events (after 8.11), with the iOS tracking permission prompt and a consent setting |
| B4 Infrastructure rename 🔑 | Ops | GitHub repos/org, `~/Herd/oliv` folder, `portal.oliv.tech` domain, demo bundle id `tech.olivdemo.app`, Firebase `oliv-mobile`, Apple Pay ids |

## What needs Ali (🔑)
Branch deletions, store accounts and releases, Figma gaps, platform order, infrastructure rename, where the daily update is posted.
