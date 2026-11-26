# Roadmap status

Owned by the `next-card` skill. One row per card. Checklist ticks live in `ROADMAP.md`.

Keep each Notes cell to 2–3 short lines: current state, open 🔑 questions, pre-deploy checks. Full history (commits, QA rounds, defaults) goes in `documentation/card-notes/<card>.md`.

Statuses: `todo` · `in-progress` · `review` (branch ready for Ali) · `blocked 🔑` · `merged` (Ali merged it)

Branches are **local only**. Nothing is pushed. Worktrees live in `~/projects/yottocode-worktrees/<repo>/<card>`.

**Product not launched (Ali, 24 Nov): there are no old app builds in use. New cards don't need old-app compatibility; B5 removes what exists.**

| Card | Track | Status | Branch | Repo | Notes |
|---|---|---|---|---|---|
| 2.1 | API | merged | card/2.1-commerce-layer | oliv | In `release/sprint-2`. Verify on a live store before launch: CartLine id format, quoted order-name search, `sourceIdentifier` on orderCreate; enable Storefront access on `custom.origin` / `custom.pack_size` metafields. Details: card-notes/2.1.md |
| 2.2 | API | merged | card/2.2-section-schema (+ mobile `card/2.2-contract-sync` from `ms-branch-new`) | oliv + yottocode-app | In `release/sprint-2`. Open (defaults taken): add `opis/json-schema` as a dev dependency? Merge extra category grids into one for Grocery, or is logging enough? Details: card-notes/2.2.md |
| 2.3 | Portal | merged | card/2.3-portal-look | oliv | In `release/sprint-2`. 🔑 Before deploy: `migrate` + `migrate:rollback --step=4` on a MySQL copy. Open: old JSON layouts in storage/app/templates → convert to presets or drop? Should pet_products / health_wellness map to Grocery? May editors see payment gateway secret keys? Sidebar 'Users' or 'Team'? In-app messages stays visible (Ali). Follow-up: onboarding Theme page still uses old inline navy styles. Details: card-notes/2.3.md |
| 2.4 | API | merged | card/2.4-customer-accounts | oliv + yottocode-app | Base backend `release/sprint-2`; merge after it, with app M2.1. 18 customer endpoints + /v1/catalog/languages; no direct Shopify calls outside the commerce layer; checkout confirm retryable on PSP outages (503/409/502), declines 402, explicit PSP status tables. QA PASS (25 Nov) at 1523312 + mapping follow-up ffd94cc. 🔑 Before launch: Storefront token needs customer read/write scopes, Admin app read_customers + data-erasure scope; verify PSP status codes in each sandbox (B9/B11). Defaults kept: classic Shopify customer accounts, area in address `company`, no buyer-IP header, sign-up says email taken. Details: card-notes/2.4.md |
| M2.1 | Mobile | merged | card/M2.1-accounts (from app `release/sprint-2`; item 1 is in release/sprint-2) | yottocode-app | Account screens on the YottoCode API, lib/Core/Shopify removed, opaque ids. QA PASS (25 Nov) at e895945. Merge after app `release/sprint-2` and with backend 2.4. 🔑 Device check before ticking item 3: sign-up/login/renew/logout/delete, saved-address checkout on each PSP, country switch, push/deep links, policy pages (full list in card-notes). 🔑 Rotate the old Storefront token (in git history). Details: card-notes/M2.1.md |
| M2.2 | Mobile | merged | card/M2.2-theme-engine | yottocode-app | In app `release/sprint-2`. Nice-to-have: placeholder widgets still hard-code greys; theme re-applied on every fetch. Details: card-notes/M2.2.md |
| M2.3 | Mobile | merged | card/M2.3-fashion-theme | yottocode-app | In app `release/sprint-2`. Item 4 (side-by-side) needs Ali's device screenshots. Open: in Fashion primary = text colour, so selected tabs/prices look like body text — use accent? Oliv branding on the account screen → B4. Details: card-notes/M2.3.md |
| 3.1 | Portal | merged | card/3.1-home-editor-v2 | oliv | In `release/sprint-2`. Nice-to-have: minimum order trusts the app's subtotal; banner-grid image keeps its old crop when a row's size changes. Details: card-notes/3.1.md |
| 3.2 | Portal | merged | card/3.2-welcome-announcement-theme | oliv | In `release/sprint-2`. Nice-to-have: preview re-reads schedules on every edit. Details: card-notes/3.2.md |
| 3.4 | Portal | merged | card/3.4-home-scheduling | oliv | Base backend `release/sprint-2` (7bfdd7f); merge after it. Per-section schedules in the client's time zone (default Dubai), Preview at, Overview in client time; onboarding theme page restyled. QA PASS (25 Nov) at 7e3ce4c. Browser check: /admin/home-screen, Store details time zone, Overview. Details: card-notes/3.4.md |
| 3.5 | API | merged | card/3.5-links-brand | oliv + yottocode-app | Base backend `release/sprint-2` (dec32a3). Guest email (client contact email, else info@yottocode.com), PSP return pages, branded theme colours, Terms/FAQ/Contact links; PSP webhooks fail closed (Tap now verified and tied to its charge); guest-email orders can't be looked up by email. QA PASS (25 Nov) at c053f9d. 🔑 Before launch: check Tamara/Tabby/Tap signing in sandbox (B9) — until then their notifications may be refused (checkout still confirms with the PSP directly); webhook URLs in PSP dashboards = {APP_URL}/api/webhooks/…; APP_URL = final domain. Details: card-notes/3.5.md |
| S1 | API | merged | card/S1-security-hardening | oliv | In `release/sprint-2`. 🔑 Before deploy: every production app_key is a lowercase UUID; the Shopify app has protected customer data access (else order status always 404s). Open: reconnect Shopify from a portal page instead of an onboarding link? Set TRACKING_OVERRIDE_SECRET anywhere (staging)? Details: card-notes/S1.md |
| 3.3 | Portal | merged | card/3.3-overview-dashboards | oliv | In `release/sprint-2`. Scheduling control → card 3.4. Open (defaults taken): failed checkouts on the attention list from 3+; schedule times in UTC. Details: card-notes/3.3.md |
| M3.1 | Mobile | merged | card/M3.1-grocery-theme | yottocode-app | In app `release/sprint-2`. Open: Grocery heading/price/button weight 800 → 700 (cosmetic, backend theme data)? Guest email / Tamara URLs → 3.5 + M3.4. Follow-up: backend re-checks availability when creating the checkout session (422 item_unavailable). Details: card-notes/M3.1.md |
| M3.2 | Mobile | merged | card/M3.2-shared-features | yottocode-app | In app `release/sprint-2`. Push link picker + Arabic push → B6. Details: card-notes/M3.2.md |
| M3.4 | Mobile | merged | card/M3.4-links-brand | yottocode-app | Base `card/M2.1-accounts` (includes its final fix); merge after M2.1 and with/after backend 3.5 and 2.4. Server address, guest email, PSP return URLs, brand colours and Terms/FAQ/Contact links from the backend; no Oliv/celavogue in lib/; confirm failures never shown as success ("payment received" screen, tied to cart + owner); Apple/Google Pay hidden until B10. QA PASS (25 Nov) at 58726c3. 🔑 Until B4 changes the native files, builds need --dart-define=YOTTOCODE_APP_SCHEME=celavogue (Android) or shared links won't open the app. Device check list in card-notes. Details: card-notes/M3.4.md |
| 3.6 | API | todo | | oliv | Payment reconciliation (was B11). Base `main`. 🔑 item 3 = sandbox check by Ali. |
| 3.7 | API | todo | | oliv | Remove old-app compatibility, server side (was B5). Base `main`. App side M3.5. |
| 3.8 | API | todo | | oliv | Webhook hardening (was B9). Base `main`. 🔑 item 3 = sandbox check by Ali. |
| 3.9 | API | todo | | oliv + yottocode-app | Apple Pay / Google Pay server side (was B10). Contract first. App side M3.6. |
| 3.10 | API | todo | | oliv + yottocode-app | Push to signed-in customers, server side (was B8). Contract first. App side M3.7. |
| M3.3 | Mobile | todo | | yottocode-app | Split 26 Nov: Inter font, per-client build, crash monitoring (no store accounts needed). No bundle id / signing / Firebase changes. |
| M3.5 | Mobile | todo | | yottocode-app | Remove old-app compatibility, app side. Pairs with 3.7 (can run in parallel). |
| M3.6 | Mobile | todo | | yottocode-app | Apple Pay / Google Pay app side. Needs 3.9. |
| M3.7 | Mobile | todo | | yottocode-app | Push to signed-in customers, app side. Needs 3.10. |
| M3.8 | Mobile | blocked 🔑 | | yottocode-app | Store release: needs App Store / Play accounts from Ali. |

## Mobile baseline (24 Nov 2026, Flutter 3.50.1, branch `ms-branch-new`)

- `flutter analyze`: **1 error**: `tokenizeCard` isn't defined on `TapPaymentService` (`lib/Screens/NonBottomBar/Checkout/Add Card Screen/ViewModel/add_card_view_model.dart:80`), which breaks the build. Also 28 warnings and 453 infos; most infos are the Flutter 3.47+ `material.dart` deprecation.
- `flutter test`: 181 passed, 6 failed.
- `flutter pub get` on this SDK rewrites `pubspec.lock`, `analysis_options.yaml` and `macos/.../GeneratedPluginRegistrant.swift`. Expect those in the first mobile commit.
- M1 is marked done, but none of this is fixed yet. The first mobile card fixes the analyzer error and the 6 failing tests before anything else.

## Log
<!-- next-card appends one line per run: date · card · what changed · commit -->
<!-- older lines: card-notes/LOG-archive.md -->
2026-11-26 · all · Ali squashed every Week 2/3 card into local `main` (both repos, not pushed) → merged; new cards base on `main` · —
2026-11-26 · plan · Ali: B11 → 3.6, B5 → 3.7 + M3.5, B9 → 3.8, B10 → 3.9 + M3.6, B8 → 3.10 + M3.7; M3.3 split, store part → M3.8 🔑 · —
2026-11-25 · 3.3 · QA re-review PASS → review · 678f583
2026-11-25 · M3.2 · welcome screens from the API, announcement bar schedule refresh, Arabic/RTL pass · 9970273, 78f2411
2026-11-25 · M3.2 · push notifications and deep links open the right screen · d11fb20
2026-11-25 · M3.2 · QA PASS → review · d11fb20
2026-11-25 · all · every card is review or blocked 🔑; loop stopped until Ali merges or answers · —
2026-11-25 · all · Ali: combined release/sprint-2 branches per repo (one commit per card) being built; scheduling pulled in as 3.4; keep native product ids; order-tracking lockout parked; In-app messages Send stays visible · —
2026-11-25 · release · app release/sprint-2 built (6 card commits on ms-branch-new; tree = card/M3.2; 731 tests pass, 0 analyzer errors) · 28568d2
2026-11-25 · release · backend release/sprint-2 built (Ali's 920b033 + 8 card commits + docs on origin/main; 811 tests pass, 2 known fails; build OK) · 786347c
2026-11-25 · decisions · Ali: brand colours over theme = yes (5a, no staff theme editor); guest email info@yottocode.com from config; portal/API domain portal.yottocode.com; all three in new backlog card B7 · —
2026-11-25 · 2.4 · added (customer accounts + remaining direct Shopify calls); M2.1 unblocked, waits on 2.4 · —
2026-11-25 · release · deploy.yml builds portal assets (npm ci + npm run build) on backend release/sprint-2 · 7bfdd7f
2026-11-25 · 3.5 + M3.4 · B7 moved into Week 3 as API card 3.5 and Mobile card M3.4 (Ali) · —

2026-11-25 · 2.4 · contract customer v1 (17 endpoints, fixtures, 89 contract tests) · 58e92d4
2026-11-25 · 2.4 · items 1–2: customer DTOs/provider + 18 /v1/customer endpoints, own tokens, wishlist table (977 tests) · b5c362b
2026-11-25 · 2.4 · item 3: last direct Shopify controllers on the provider + GET /v1/catalog/languages + guard test (1019 tests); QA running · e52c369
2026-11-25 · 2.4 · QA FAIL (renew resets password-guess limit, array email 500, client name in test); fix pass running · e52c369
2026-11-25 · 2.4 · QA fix pass (password-guess limit per customer, session re-check, delete needs password; 1031 tests); re-QA running · 03e79ad
2026-11-25 · 2.4 · re-QA PASS → review · 03e79ad
2026-11-25 · M2.1 · contract sync customer v1 + catalog v1 into app (794 tests) · ff02ace
2026-11-25 · 3.4 · scheduling in the Home screen editor + client time zone (828 tests); QA running · 7e3ce4c
2026-11-25 · release · package-lock.json committed so deploy `npm ci` works (verified npm ci + build) · dec32a3
2026-11-25 · 3.4 · QA PASS → review · 7e3ce4c
2026-11-25 · 3.5 · guest email, PSP return URLs, brand colours over theme in app-config/home (866 tests); QA running · e4785ca
2026-11-25 · 3.5 · QA PASS → review · e4785ca
2026-11-25 · M2.1 · item 2: account screens on the YottoCode API, own customer token, delete account (859 tests); item 3 running · 2056310
2026-11-25 · M2.1 · item 3: lib/Core/Shopify removed, opaque ids, X-Country (849 tests); QA running · ff42f0a
2026-11-25 · M2.1 · QA FAIL (renew race signs out, webview trusts deep-link hosts); fix pass running · ff42f0a
2026-11-25 · M2.1 · QA fix pass (renew race, webview hosts, wishlist, cart clear, log redaction; 867 tests); re-QA running · dde8a0a
2026-11-25 · M2.1 · re-QA FAIL (401 during an in-flight renew signs out) → blocked 🔑 · dde8a0a
2026-11-25 · M3.4 · links, guest email, return URLs and brand colours from the backend; old brand strings gone from lib/ (904 tests); QA running · e44fa4d
2026-11-25 · M3.4 · QA FAIL (legal/help rows do nothing when tapped); fix pass running · e44fa4d
2026-11-25 · M3.4 · QA fix pass (hide unavailable info rows, newest colours, return pages only, guest email error; 912 tests); re-QA running · 9d27054
2026-11-25 · M3.4 · re-QA PASS → review · 9d27054
2026-11-25 · all · every card is review or blocked 🔑 (M2.1 waits on Ali, M3.3 on store accounts); loop stopped · —
2026-11-25 · decisions · Ali: "do whatever you think is best" → M2.1 one more fix pass; Tamara (and other PSP) webhooks fail closed; guest email = client contact email, info@yottocode.com fallback; clients can set Terms/FAQ/Contact page links; other 🔑 defaults kept (classic Shopify accounts, area in company, no buyer-IP header yet, sign-up says email taken) · —
2026-11-25 · 3.5 · reopened for webhook fail-closed, per-client guest email, Terms/FAQ/Contact page links · e4785ca
2026-11-25 · M2.1 · final fix pass (401 during in-flight renew; 870 tests); re-QA running · e895945
2026-11-25 · M2.1 · final re-QA PASS → review (device check pending); merged into card/M3.4-links-brand · e895945
2026-11-25 · 3.5 · follow-up: PSP webhooks fail closed (Tap now verified), per-client guest email, Terms/FAQ/Contact links (894 tests); QA running; M3.4 app side running · fbf153e
2026-11-25 · 3.5 · follow-up QA FAIL (old contact email unlocks old guest orders); fix pass running · fbf153e
2026-11-25 · M3.4 · Terms/FAQ/Contact from app-config, rows follow config load (923 tests); re-QA running · 3ad2235
2026-11-25 · M3.4 · re-QA PASS at 3ad2235; fixing confirm-failure-shown-as-success (pre-existing) · 3ad2235
2026-11-25 · 3.5 · follow-up fix pass (guest-email provenance flag, Tap charge match, APS signature input; 900 tests); re-QA running · c053f9d
2026-11-25 · 3.5 · follow-up re-QA PASS → review · c053f9d
2026-11-25 · M3.4 · confirm failures no longer shown as success (retry + "payment received" screen; 930 tests); hiding stub Apple/Google Pay · e1d9274
2026-11-25 · M3.4 · Apple/Google Pay hidden until a real charge path (936 tests); re-QA running · 5606e90
2026-11-25 · M3.4 · re-QA FAIL (pending confirm clears another basket); fix pass running · 5606e90
2026-11-25 · 2.4 · reopened: confirm 503 instead of 402 when the PSP call fails · 03e79ad
2026-11-25 · 2.4 · confirm: PSP unreachable → 503 retryable, not 402 (1037 tests); follow-up for pending/credential errors running · b875984
2026-11-25 · M3.4 · fix pass (pending confirmations tied to cart + owner; 944 tests); re-QA running · 58726c3
2026-11-25 · 2.4 · confirm: pending → 409, PSP credential errors → 502 (1039 tests); re-QA running · 3c79597
2026-11-25 · M3.4 · re-QA PASS → review · 58726c3
2026-11-25 · 2.4 · QA FAIL (terminal PSP states loop as pending; APS success code 14 never creates an order); fix pass running · 3c79597
2026-11-25 · 2.4 · fix pass: explicit PSP status mapping (APS success code now creates the order), retry loop capped (1065 tests); re-QA running · 1523312
2026-11-25 · 2.4 · re-QA PASS at 1523312; small mapping follow-up running · 1523312
2026-11-25 · 2.4 · safer PSP mappings (charged-but-unclear cases → staff, not declined; 1072 tests) → review · ffd94cc
2026-11-25 · all · every card is review or blocked 🔑 (M3.3 waits on store accounts); loop stopped · —
