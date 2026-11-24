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
- [ ] Contract DTOs: Product, Variant, Collection, Category, Brand, Cart, Order
- [ ] `CommerceProvider` interface + `ShopifyProvider` (catalog, menu, cart, orders)
- [ ] Endpoints for catalog, search, brands, cart; orders go through the provider
- [ ] Short guide for future adapters (WooCommerce, BigCommerce, Adobe Commerce, OpenCart)

**2.2 Section schema + themes `[API]`** — hand-off to mobile
- [ ] Versioned section schema: announcement bar, hero, shop by category/brand, product rail, promo banner, banner pair; text as `{en, ar}`
- [ ] `Theme` model with tokens, allowed sections, default order, image ratios; seeds `fashion` + `grocery`
- [ ] `/v1/home` v2 returns theme + sections; existing layouts migrated; `Cache::flush()` removed
- [ ] Shared JSON fixtures tested on both sides

**2.3 Portal look & navigation `[Portal]`**
- [ ] Filament theme with yottocode.com colors, type and radius (light + dark)
- [ ] UI naming: Tenant → Client, Packages → Plans, Home layout → Home screen, etc.
- [ ] New client and staff sidebars; App Settings split into Branding · Store details · Checkout options

### Phase M2 · App on YottoCode API + Fashion theme `[Mobile]`
**M2.1 App runs only on YottoCode API**
- [ ] Catalog, search, product, cart and checkout call the YottoCode API
- [ ] Direct Shopify code (`lib/Core/Shopify`) removed; full purchase works on device

**M2.2 Theme engine**
- [ ] Section renderer (`type → widget`), unknown types skipped safely
- [ ] Theme tokens → `ThemeData`; no hard-coded colors in screens
- [ ] Reads `/v1/home` v2 from card 2.2

**M2.3 Fashion theme, all screens**
- [ ] Current design captured as the Fashion theme (tokens + section widgets)
- [ ] Every screen restyled from tokens: home, listing, product, search, cart, checkout, account, orders, wishlist
- [ ] Side-by-side check against current app screenshots

---

## Week 3 — 30 Nov–6 Dec

### Phase 3 · Content editing + dashboards `[Portal & API]`
**3.1 Home screen editor v2 `[Portal]`**
- [ ] Sections limited to the client's theme; show/hide; drag to reorder; tabs per top category
- [ ] One link picker (product, collection, category, brand, URL)
- [ ] Category/brand grid sources: categories · brands · mixed · auto from menu
- [ ] Image upload crops to the theme's ratio; draft → publish; live preview

**3.2 Welcome screens, announcement bar, theme choice `[Portal]`**
- [ ] 3 welcome-screen presets (content only); current intro data migrated
- [ ] Announcement bar section
- [ ] Client picks Fashion or Grocery during onboarding

**3.3 Overview dashboards `[Portal]`**
- [ ] Client Overview: sales tiles, orders chart, live content
- [ ] Staff Overview: client tiles, onboarding funnel, clients needing attention

### Phase M3 · Grocery theme + release `[Mobile]`
**M3.1 Grocery theme from Figma (Grandiose UI)**
- [ ] Figma inventory; gaps flagged 🔑
- [ ] Grocery tokens, components and all screens (same list as M2.3)
- [ ] Grocery behaviour: unit/weight display, add-to-cart stepper, minimum order message
- [ ] Design parity check against Figma frames

**M3.2 Shared app features**
- [ ] Welcome screens and announcement bar rendered from the API
- [ ] Arabic: RTL layout and `{en, ar}` content in both themes
- [ ] Push notifications open the right screen (deep links)

**M3.3 Release-ready**
- [ ] Repeatable per-client build (flavor + app key → signed iOS/Android build)
- [ ] TestFlight + Play internal track pipeline 🔑 store accounts
- [ ] Crash monitoring on; smoke test of both themes on real devices

---

## Backlog (after week 3)

| Card | Track | Contents |
|---|---|---|
| B1 Campaigns | Portal + Mobile | Scheduling (start/end), landing pages + deep links, schedule calendar, push link picker, version restore |
| B2 Arabic editing & insights | Portal | AR/EN side-by-side editing, banner tap tracking, content performance, View as client |
| B3 More commerce platforms 🔑 order | API | WooCommerce, BigCommerce, Adobe Commerce, OpenCart adapters |
| B4 Infrastructure rename 🔑 | Ops | GitHub repos/org, `~/Herd/oliv` folder, `portal.oliv.tech` domain, demo bundle id `tech.olivdemo.app`, Firebase `oliv-mobile`, Apple Pay ids |

## What needs Ali (🔑)
Branch deletions, store accounts and releases, Figma gaps, platform order, infrastructure rename, where the daily update is posted.
