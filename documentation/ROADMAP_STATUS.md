# Roadmap status

Owned by the `next-card` skill. One row per card. Checklist ticks live in `ROADMAP.md`.

Keep each Notes cell to 2–3 short lines: current state, open 🔑 questions, pre-deploy checks. Full history (commits, QA rounds, defaults) goes in `documentation/card-notes/<card>.md`.

Statuses: `todo` · `in-progress` · `blocked 🔑` · `merged` (done and on `main`)

Work is committed **locally on `main`** in both repos (since 5 Dec 2026; the Branch column shows older cards' branches). Nothing is pushed.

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
| 3.6 | API | merged | card/3.6-payment-reconciliation | oliv | Merged locally (26 Nov, be28ea2) after a 3rd and 4th fix pass; QA PASS at b0cdc36 (1267 tests). Adds 409 `order_with_store` (the app doesn't handle it yet → B16). 🔑 Before deploy: sandbox-check APS codes 006/071/777–784/036 + CHECK_STATUS by merchant_reference; is the staff alert volume OK? Paid amount vs session → B15. Details: card-notes/3.6.md |
| 3.7 | API | merged | card/3.7-remove-old-compat | oliv | Merged locally (26 Nov, 17259cf) with app M3.5. Deploy: migrate (drops home_tabs.layout_data). |
| 3.8 | API | merged | card/3.8-webhook-hardening | oliv | Merged locally (26 Nov, 5c74566). 🔑 Tap sandbox: Charges in major units / string amounts. Shopify webhook URLs set by hand (→ B12). |
| 3.9 | API | merged | card/3.9-wallet-payments | oliv + yottocode-app | Merged locally (26 Nov, cbd8c05) with app M3.6. 🔑 Apple Pay merchant id per client, Google Pay production id, sandbox wallet charges. |
| 3.10 | API | merged | card/3.10-customer-push | oliv + yottocode-app | Merged locally (26 Nov, c59d0f8) with app M3.7. Deploy: migrate (2026_12_08_*). Hardening → B14. |
| 3.11 | API | merged | card/3.11-tamara-server | oliv + yottocode-app | Merged locally (26 Nov, 93ecb83) with app M3.9. 🔑 Rotate every client's Tamara API token; ask APS for new access codes. |
| M3.3 | Mobile | merged | card/M3.3-release-ready | yottocode-app | Merged locally (26 Nov, 858bdc2). Client flags are gone (home_v2, wallet_payments): a client config that still has them fails the build. 🔑 Real Xcode/Android build via scripts/build_client.sh. |
| M3.5 | Mobile | merged | card/M3.5-remove-old-compat | yottocode-app | Merged locally (26 Nov, 5006019) with 3.7 and 3.6. |
| M3.6 | Mobile | merged | card/M3.6-wallet-payments | yottocode-app | Merged locally (26 Nov, 8551264) after a 3rd fix pass; QA PASS at 5aee381. LOW follow-ups → B16. 🔑 Device tests: wallets, KWD on APS/Tap, sign-out with a kept wallet session. Details: card-notes/M3.6.md |
| M3.7 | Mobile | merged | card/M3.7-customer-push | yottocode-app | Merged locally (26 Nov, 3712d7c) with 3.10. 🔑 Device test: push after sign-in/sign-out. |
| M3.9 | Mobile | merged | card/M3.9-tamara-server | yottocode-app | Merged locally (26 Nov, 2b85b3e) with 3.11. 🔑 Device test: Tamara via the server (en/ar), APS card with the server's merchant reference. |
| 3.12 | API | merged | card/3.12-paid-amount-check | oliv | Merged locally (27 Nov, 035f7fd). QA PASS (26 Nov) at bc8fc3a (1535 tests). Fails closed: a paid answer without an amount places no order (`payment_pending`, then flagged `psp_answer_unclear`). New 409 `payment_review`; merge with app M3.10. 🔑 APS sandbox: does CHECK_STATUS return `merchant_reference` + `authorized_amount`/`captured_amount` (minor units) + `currency`? Until confirmed, APS payments may be flagged for staff instead of placed. Replay of one payment on a same-total session → 3.13. |
| 3.13 | API | merged | card/3.13-old-wallet-endpoints | oliv | Merged locally (27 Nov, ed53167). QA PASS (26 Nov) at 3cd683c (1585 tests). Base 3.12: merge after it. Deploy: migrate (unique payment id per client; renames existing duplicates). 🔑 Tamara sandbox: authorise response; APS sandbox: CHECK_STATUS with Apple Pay credentials. LOWs → B17. |
| 3.14 | API | merged | card/3.14-shopify-compliance | oliv | Merged locally (27 Nov, 783dfdd). QA PASS (27 Nov) at 7cc427e (1541 tests). Deploy: migrate; `php artisan commerce:register-webhooks`; check no two active clients share a shop domain. 🔑 Partner dashboard compliance URLs; scope for customer data erasure; shop/redact keeps the client + emptied financial records: OK? Encrypt `shopify_client_secret`? Export retention? A client with a leftover custom secret loses platform webhooks → B17. |
| 3.15 | API | merged | card/3.15-push-hardening | oliv | Merged locally (27 Nov, 1766e0b). QA PASS (27 Nov) at 273ae74 (1514 tests). Deploy: migrate (push_token unique per client). 🔑 Add `read_customers` to the Shopify app + production SHOPIFY_APP_SCOPES (stores re-approve; Protected Customer Data). Known limit: anyone with an account can relink a device whose push token they know (needs device attestation to close). Failed app logout → B17. |
| M3.10 | Mobile | merged | card/M3.10-checkout-followups | yottocode-app | Merged locally (27 Nov, 5d86167). QA PASS (26 Nov) at b6390d8 (1221 tests). Merge with/after backend 3.12 (`payment_review`). Ali: a guest who signs in is treated as the same shopper; after `payment_review` the bag is kept. Device checks in card-notes/M3.10.md |
| 3.16 | API | merged | card/3.16-payment-shopify-followups | oliv | Merged locally (27 Nov, 30b200e). QA PASS (27 Nov) at c73a28b (1655 tests). APS callback removed (404). 🔑 Tamara: an approval after the checkout expired/failed is not taken (no charge, staff alerted) instead of placing the order: OK? 🔑 Check the APS back-office for a Transaction Feedback URL pointing at the old callback and clear it. LOWs → B18. Details: card-notes/3.16.md |
| M3.11 | Mobile | merged | card/M3.11-app-followups | yottocode-app | Merged locally (27 Nov, 4cce841). QA PASS (27 Nov) at abb4d83 (1251 tests). Sign-out is now immediate; the server logout runs in the background and is retried on start/resume. One narrow LOW left (renewal finishing mid sign-out write). Device checks in card-notes/M3.11.md |
| 3.17 | Portal | merged | card/3.17-branding-one-section | oliv | Merged locally (4 Dec, 65b0cfa). QA PASS (28 Nov). Clients see one Branding section; only staff switch themes. 🔑 Onboarding still lets a new client pick Fashion/Grocery by name: keep, or staff choose? Details: card-notes/3.17.md |
| 3.18 | API | merged | card/3.18-client-languages | oliv | Merged locally (4 Dec, d6d620b; intro texts merged with 3.17's wording). QA PASS (28 Nov) after one fix pass. Deploy: DB backup, migrate (2 migrations; text conversion can't be undone), config:clear, queue:restart, staff check each client's languages + default. 🔑 Optional text left only in a removed language is dropped on the next save of its page: OK? Details: card-notes/3.18.md |
| M3.12 | Mobile | merged | card/M3.12-client-languages | yottocode-app | Merged locally (4 Dec, 787eb2c) with the contract synced from backend main (5d766f9; 1301 tests, 0 analyzer errors). Device checks in card-notes/M3.12.md |
| 3.19 | API | merged | card/3.19-image-paths | oliv | Merged locally (4 Dec, ae1fbab). QA PASS after one fix pass (1725 tests). Deploy: migrate (converts stored image addresses to paths; can't be undone), storage:link on each server. A missing welcome image hides the welcome screens (invalid document), as before. LOW left: an outside URL with /storage/<our folder>/ in its path is treated as ours. |
| 3.20 | API | merged | card/3.20-firebase-push | oliv | Merged locally (4 Dec, 7ff29d2). QA PASS after one fix pass (1768 tests). Deploy: composer install (google/auth), migrate (deletes OneSignal device rows), remove ONESIGNAL_* from .env + config:clear, queue:restart with a database-queue worker (sends over 200 devices are queued), swagger; staff upload each client's Firebase files. Pushes reach devices only once the app ships M3.13. |
| 3.21 | API | merged | card/3.21-landing-pages | oliv | Merged locally (4 Dec, 000d1e0) over 3.20/3.22: push test moved to the Firebase fake, start/end dates stored as dateTime (2038 limit). QA PASS (1885 tests). Deploy: composer install, migrate, swagger, npm run build, storage:link. LOWs left: picker queries not memoized, theme-switch confirm doesn't list landing widgets, rare rename race. |
| M3.13 | Mobile | merged | card/M3.13-firebase-push | yottocode-app | Merged locally (4 Dec, bbc0b27) with the contract synced from backend main (1358 tests, 0 analyzer errors). QA PASS after two fix passes. 🔑 iOS device check: token registers, closed-app tap opens its screen, background tap, foreground banner only. 🔑 Xcode: remove the OneSignal extension target + Podfile block + app group, pod install, commit Podfile.lock; aps-environment is development. |
| M3.14 | Mobile | merged | card/M3.14-landing-pages | yottocode-app | Merged locally (4 Dec, dbb3661) with the contract synced from backend main 000d1e0 (1442 tests, 0 analyzer errors). Device checks in the Log. |
| 3.22 | Portal | merged | card/3.22-no-template-at-signup | oliv | Merged locally (4 Dec, d01291f). QA PASS after one fix pass (1767 tests). Sign-up has 5 steps; Branding = brand section + collapsed App template (Template N, owner/admin or staff can switch). Deploy: npm run build (CSS). |
| M3.8 | Mobile | blocked 🔑 | | yottocode-app | Store release: needs App Store / Play accounts from Ali. |
| M4.1 | Mobile | merged | main | yottocode-app | On main (5 Dec, 543739c). QA PASS (1444 tests). Open: release workflow also on Flutter 3.50.1 OK? CI tests run on Linux, goldens made on macOS: move job to macOS or skip goldens in CI? Details: card-notes/M4.1.md |
| 4.1 | API | merged | main | oliv | On main (5 Dec, 0ac438c). QA PASS (1893 tests). Open: remove APS `sha_response_phrase` entirely or keep optional? Paid-twice alert also fires from PSP webhooks: OK? LOW: mismatch-drop alert title says "closed checkout". Details: card-notes/4.1.md |
| M4.2 | Mobile | merged | main | yottocode-app | On main (5 Dec, 661669c). QA PASS (1467 tests). 🔑 Default = YottoCode mark on white, or a plain tile? Client icon/splash source: by hand or portal upload + export command? Dark splash needed? Device checks + 2 LOW restore edge cases in card-notes/M4.2.md |
| 4.2 | Portal | merged | main | oliv | On main (5 Dec, 5e437ec). QA PASS (1934 tests). 🔑 Do Tabby/Tap sandbox keys always start `sk_test_` (used for the Test Mode check)? Run Test connection once on real APS + Tamara sandbox gateways. Also test APS Apple Pay keys when set? Details: card-notes/4.2.md |
| M4.3 | Mobile | merged | main | yottocode-app | On main (5 Dec, e594b63). QA PASS after one fix pass (1469 tests). A renewal that finishes during sign-out never puts its token in use; the token is revoked. LOW: rare sign-in-during-sign-out races need one session-write queue (backlog?). Details: card-notes/M4.3.md |
| 4.3 | API | merged | main | oliv | On main (6 Dec, fee251c). QA PASS (1942 pass, 1 skipped: live-Redis test, no local Redis). 🔑 Which Redis (Forge local or managed shared)? R2 account/bucket + public AWS_URL? Copy existing uploads to R2 by artisan command or rclone? Before R2 switch: check an upload works (public-read ACL). Details: card-notes/4.3.md |
| M5.1 | Mobile | merged | main | yottocode-app | On main (6 Dec, ef2c23b). QA PASS (1339 pass + 130 golden on macOS). 🔑 CI test job and step have `continue-on-error: true`, so failing tests never turn CI red or stop the builds: remove both? Details: card-notes/M5.1.md |
| 5.1 | Portal | merged | main | oliv | On main (6 Dec, 31735e3). QA PASS; LOW fixes e8f663c (1960 tests). Deploy: migrate. 🔑 Separate icon background colour, or keep the splash colour? Reject non-square/small splash, or only guide? Details: card-notes/5.1.md |
| M5.2 | Mobile | merged | main | yottocode-app | On main (6 Dec, f7118f8 + QA fixes 3d043fb, 0a9d736). QA PASS, fix commit re-reviewed PASS. 🔑 Should an icon/splash in clients/<client>.json win over the portal's (current), or the portal first? Device checks: real Ctrl-C during generators, `--backend` build for a client with uploads. Details: card-notes/M5.2.md |
| 5.2 | Portal | merged | main | oliv | On main (6 Dec, eb0230f + QA fixes e15d550; 1987 tests). Deploy: migrate (payment_test_runs). 🔑 Sandbox checks: Tamara/Tabby test buyer + KWD; Tamara webhook signature (HMAC vs tamaraToken JWT, affects real webhooks too); Tabby webhook URL registered in the account; APS hosted-page fields + return signature. Details: card-notes/5.2.md |
| 5.3 | Portal | merged | main | oliv | On main (6 Dec, 114bd68). QA PASS (1999 pass). Deploy: migrate, queue worker for mail. 🔑 Return app status in the mobile API? List "Needs your action" clients on the staff attention list? Email support line: name an address or "reply to this email"? Details: card-notes/5.3.md |
| 5.4 | Portal | merged | | oliv | On main (6 Dec, aa44540 + QA LOW fix 2ba5359). QA PASS (2024 pass). Deploy: migrate (payment_gateways.connection_tested_at). 🔑 Client upload/contact for icon+splash? Require a live-mode test? Store details minimum? Stripe/PayPal/Telr can't tick the payment line. Details: card-notes/5.4.md |
| 5.5 | Portal | merged | | oliv | On main (6 Dec, f9e4b0c + QA LOW fix 34f92d9). QA PASS (2056 pass). 8 guides at /admin/guides, linked from their forms; screenshot boxes for Ali 🔑. 🔑 Invite email (GUIDES_INVITE_EMAIL), .csr to support@?, Shopify sales channel name, provider menu paths, Tap Apple Pay merchant id: we create it or Tap provides? Details: card-notes/5.5.md |
| 6.1 | Portal | merged | main | oliv | On main (6 Dec, dd7aae3, 9c94450 + QA fix 9c254b5). QA PASS after one fix pass (2085 pass). 🔑 Clients set the splash colour too, or staff only? Demo build marker for M6.1 (`--demo` flag or `demo: true`)? Reject or ignore icon/splash in clients/<client>.json? Browser check of Branding. Details: card-notes/6.1.md |
| M6.1 | Mobile | merged | main | yottocode-app | On main (6 Dec, 2f5ca9f). QA PASS (1377 pass + tool 110). `--demo` keeps YottoCode defaults; config icon/splash ignored with a warning. 🔑 Refuse config icon/splash instead? `--demo` OK? White icon background with no theme? Device check: real `--backend` build iOS + Android. Backend LOW fixed (f2b54f1). Details: card-notes/M6.1.md |
| 6.2 | Portal | merged | main | oliv | On main (6 Dec, 3c57822, 237b0cc, 09753e9, 6fbc00b). QA PASS (2108 pass); LOW fixes done (4a87a44, 0d97bec, 0aad8ad). 🔑 Store name = client name, or a separate field the app gets? Keep privacy policy in Ready to publish? Badge: full reason or 80 chars? Details: card-notes/6.2.md |
| 6.3 | API | merged | main | oliv | On main (6 Dec, 1bd1353, 0b287da, 42a2468, 6944c46). QA PASS (2144 pass). Deploy: DB backup, migrate (encrypts Shopify secrets; keep APP_KEY). 🔑 APS test-payment return recorded unsigned, status check decides: OK? Client admins may reconnect Shopify too (changes S1 rule)? Moving to another store keeps old collections until Sync: auto-sync or notice? `composer test` now exceeds Composer's 300 s timeout. Details: card-notes/6.3.md |
| 6.4 | Portal | merged | main | oliv | On main (6 Dec, 8d5ddef, 8c1c585, 928d781). QA PASS (2153 pass). 🔑 Admins can't add a provider (owner only): OK? Non-public but not secret fields (APS sha_type, Tamara webhook id, Apple Pay domain) also hidden from admins: separate secret flag? Mask plain-text secrets/PEM for owners? Staff keep 'Users': OK? Details: card-notes/6.4.md |
| 6.5 | Portal | merged | main | oliv + yottocode-app | On main (7 Dec, e274eeb, 1bc5f0b; app contract 108ed8f). QA PASS (2180 pass); fixes 0e43101 (seeder never overwrites staff edits). Deploy: migrate (fills design tokens). App contract tests fail until M6.2. 🔑 Gap as a step name (not px)? Grocery selected tab = primary or text_primary (bottom nav)? Grocery weights 800 or 700? New themes default to Fashion values? Browser check /admin/design-system. Details: card-notes/6.5.md |
| M6.2 | Mobile | merged | main | yottocode-app | On main (7 Dec, 64bd766, dd9bf98; QA fixes 84a3697, 3c90107, 2a945c8). QA PASS after fixes (1530 pass). Missing/unknown v1.3 values fall back per field (logged). 🔑 Fashion button weight 500 (6.5 default) or 600? Fallback-theme wishlist price bold or 600? Device check: accent tabs, chips, prices on a fashion client. Details: card-notes/M6.2.md |
| 6.6 | Portal | merged | main | oliv | On main (7 Dec, 55ca800, 514380a; QA fixes bfd150e). QA PASS (2214 pass). Deploy: migrate (tenants.store_reset_requested_at); queue worker must run. Owner resets from Store details (not when Live); staff from the Client form any time; saves refused while pending. Browser check: /admin/store-details (owner/admin/Live, light+dark), Client form button, onboarding holding page. Details: card-notes/6.6.md |
| M6.3 | Mobile | merged | main | yottocode-app | On main (6 Dec, 6a5eafb). QA PASS (1365 pass; simulator build OK). 🔑 Remove the App Groups capability, the onesignal group and the old extension App ID in the Apple Developer portal and regenerate profiles before the next device build? Details: card-notes/M6.3.md |
| M6.4 | Mobile | merged | main | yottocode-app | On main (7 Dec, 7314d23, e27dcaa). QA PASS (1423 + 130 goldens + 126 tool). Client builds bake theme.json from client:app-assets (--dart-define-from-file); start order cached → baked → fallback; --demo keeps fallback. 🔑 play-store-release.yml / distribute.sh / CI build without build_client (no client theme or defines): route client store builds through build_client? Device check: client build first start offline shows the client's weights/roles. Details: card-notes/M6.4.md |
| 6.8 | Portal | merged | main | oliv | On main (7 Dec, 2c84dcd, 3fee9e6, 130fe64; QA fixes 7da759b, 4df81f7). QA PASS (2285 pass). Deploy: migrate (stripe_webhook_events, subscriptions.activated_at backfill); queue worker for mails; Stripe endpoint events: checkout.session.completed, invoice.payment_succeeded, invoice.payment_failed, customer.subscription.updated, customer.subscription.deleted; turn off Stripe receipt emails. 🔑 past_due app keeps working during Stripe retries (today 404 at first failure)? Support address support@ or info@? PNG email logo? Manual Stripe test-mode run (steps in card-notes). Details: card-notes/6.8.md |
| 6.7 | API | merged | main | oliv | On main (7 Dec, 07d3105; QA fixes 06c9d3e). documentation/LAUNCH_CHECKLIST.md: security, Shopify app, payment sandbox, Stripe billing, email, deploy (in order), store accounts, real-phone pass, open decisions for Ali. queue:restart uncommented and customer scopes added (d65f653); Ali sets SHOPIFY_APP_SCOPES in production. Details: card-notes/6.7.md |
| 6.9 | API | merged | main | oliv | On main (7 Dec, 7970f95, d54be5e, 6002266, b661da9, 2f5bcd6; QA fixes 0c02ccd, f1bd7c0). QA PASS (2336 pass). Deploy: migrate (tenants.past_due_since); APP_URL public https (email logo). 7-day grace (YOTTOCODE_BILLING_GRACE_DAYS); Stripe never lifts a staff suspension; Client form shows billing statuses, staff only suspend/resume; client:app-assets writes theme.json. 🔑 Resuming a suspended past-due client gives a fresh 7-day grace: keep, or resume to the original grace end / app stopped? Details: card-notes/6.9.md |
| 6.10 | API | merged | main | oliv | On main (11 Dec, 43fb04c, 45c4bdf). QA PASS (509 targeted). Sign-up signs the owner in (portal still held until Stripe confirms payment); Finish links to /admin; sign-up limiter keyed by IP only (named limiter `signup`); signed-in user is logged out before the new owner is signed in. |
| 6.11 | Portal | merged | main | oliv | On main (12 Dec, 645cb0e, 678db86, f0d8075, 72fb532 + arrows fix). QA FAIL (CSS cascade after moving the app drawing CSS) → all preview rules now in public/css/phone-frame.css, guard test; re-review PASS (265 targeted, 491 Filament). Wizard steps: description + live phone preview (Branding, Categories with reorder arrows, Store info). 🔑 Check real wizard pages with real logo/collection images; /admin/home-screen, /admin/welcome-screens, landing editor still look right; keep the Store info "Contact us" block? (the app shows no contact details screen). Branding preview uses the chosen theme once 6.13 lands. |
| 6.12 | Portal | merged | main | oliv | On main (12 Dec, b9e9e82, 3ba1982, 64fee48, 2468d45). QA PASS + fixes (menu named in Store details, layout claims softened, info tip moved out of the heading); 357 targeted + 492 Filament pass. Wizard says "Choose your categories", info-tip component, same wording in Store details/guide/email. 🔑 Look at /admin/settings/store-details. flutter-menu still named in staff/portal hints until 6.16 (edit categories in the portal). Wizard not translated to Arabic. |
| 6.13 | Portal | merged | main | oliv | On main (12 Dec, f0f5318, 0419777, 7e31e7c, 923d0b0, da1ba75, fe85b96, ac41605, f9bfd09, 598da02). QA FAIL (skipped template, false saved message, two meanings of template, seeder in migration) → fixed → re-review PASS (full suite 2400 pass). Wizard: Connect store → Template → Branding → Categories → Store info → Finish; four starter templates (Fashion Classic/Showcase, Grocery Fresh market/Weekly deals); new clients start with a filled Home. Deploy: migrate, then `php artisan db:seed --class=StarterPresetSeeder` once on an existing DB (fresh install: db:seed). 🔑 Starter Home is published at once (publish checklist line ticked after the wizard): keep, or write as a draft the client publishes? Browser check: /admin/branding and /onboarding/{id}/template with a connected store. |
| 6.14 | Portal | merged | main | oliv | On main (11 Dec, 95ae627, 29c626f + cleanup). QA PASS (900 targeted). One shared <x-phone-frame> (public/css/phone-frame.css) used by Home, welcome, landing, notification, template and Branding previews; theme values and app sizes drawn; screenshots in card-notes/6.14-screenshots. Not drawable exactly: app greeting/search/tabs, bundled fonts, real phone proportions, product pictures. 🔑 Look at /admin/home-screen, /admin/welcome-screens, landing editor, preset editor (Arabic too). Wizard and template steps must use <x-phone-frame size="sm">. |
| 6.16 | Portal | merged | main | oliv | On main (12 Dec, 04ee0a0, b790d62, 662bcd6, 3fe2d26 + pagination cap, lock TTL 120s). QA PASS twice (full suite 2431 pass). Store details > Categories: pick/reorder with phone preview, Save writes the Shopify menu (StoreCategories service shared with the wizard); sync button only for changes made in Shopify; failures keep the old selection. 🔑 Try it with a real connected store (menu write only tested against mocks; GraphQL validated against Admin API 2025-10); stores connected before write_online_store_navigation need to reconnect. Backlog: unify ShopifyAdminService/ShopifyStorefrontService API_VERSION with config services.shopify.api_version; a bare 403 (frozen shop) shows the reconnect message. |
| 6.15 | Portal | merged | main | oliv | On main (12 Dec, ab1fa4d). QA PASS (full suite 2407 pass; checked in real Chrome: typing, focus, picture dropzone, dots, Next/Skip, Arabic). Welcome preview follows the edited slide; dots/Next/Skip switch it. LOW (kept): each focus/click costs about 2 Livewire round trips (server dispatch even when already on that slide); gate it client-side if it ever feels slow. 🔑 Look at /admin/welcome-screens with Three slides. |
| 7.1 | API | merged | main | oliv | On main (14 Dec, 44f24e7, c6bb312). QA PASS after one fix pass (2448 pass). Prices per plan + country, AE default (config `yottocode.pricing_country`), cents rounded. Migration checked on SQLite and MySQL 8; existing pricing rows go to the lowest-id plan. 🔑 CLAUDE.md's pricing line should say per plan (agents don't edit it). Details: card-notes/7.1.md |
| 7.2 | API | merged | main | oliv | On main (14 Dec, 971abba, f69064d, ac163b9, 5743b9a). QA PASS twice (2493 pass). Add-ons recurring / one-time (once, per hour) / priced on request; extras charged once at sign-up and bought again on the new Extras page (recorded only when Stripe confirms); old USD addons.price dropped. Follow-up commit (subscribe only what Stripe charged; dedupe with a deleted add-on) in progress, reviewed with 7.3. 🔑 The real Add-ons page (recurring add-ons after sign-up) was removed by mistake in the brief: restore it? Details: card-notes/7.2.md |
| 7.3 | Portal | merged | main | oliv | On main (14 Dec, 4a9b4c2, 43707a7, b03f801; with the 7.2 follow-up beb63da). QA PASS after one fix pass (2524 pass). Three-plan page matched to the Figma frames; ?plan=<slug>&billing= preselects; subscribe() refuses inactive/unpriced plans; prices show "AED" (the fonts lack the dirham sign). New packages.slug + is_popular. 🔑 Local MySQL has 16 pending migrations (/subscriptions 500s locally until `php artisan migrate`). Details: card-notes/7.3.md |
| 7.4 | API | merged | main | oliv | On main (14 Dec, 1997cbd, 2e74315, aa05152, df67553). QA PASS (2534 pass; seeder run twice on scratch MySQL, second run all unchanged). Prod: `migrate --force`, then `db:seed --class=PlansSeeder --force` (LAUNCH_CHECKLIST). Deletes placeholder plans/add-ons with their test subscriptions; only AE active. 🔑 Check YOTTOCODE_PRICING_COUNTRY is AE or unset on prod first. Details: card-notes/7.4.md |
| 8.1 | API | merged | main | oliv | On main (19 Dec, 93a2694). QA PASS (2541 pass). Starter templates ship by migration (adds only missing, by theme + name). 🔑 Prod: next deploy's migrate adds them; sooner: `php artisan db:seed --class=StarterPresetSeeder --force`. A starter template deleted on purpose comes back once. Details: card-notes/8.1.md |
| 8.2 | Portal | merged | main | oliv | On main (19 Dec, 6a0a4e4, 3f3238d, 3a15fec, 88e3c83). QA PASS twice (2602 pass). Setup page + one SetupChecklist; portal locked only while Setting up; wizard uploads icon/splash; Firebase "I've invited YottoCode". Deploy: migrate (`tenants.firebase_invited_at`). 🔑 Confirm: wizard requires icon + splash; Extras open while locked. Details: card-notes/8.2.md |
| 8.3 | Portal | merged | main | oliv | On main (19 Dec, a58c900, 7b09dff, aa44d9b). QA PASS (2624 pass). Before-you-connect checks, guide renamed "Connecting your Shopify store" with the [TFA] fix, every failed return lands back with Try again; a connect is refused only when Shopify confirms access is missing. 🔑 Watch the first real connect's log; guide needs a screenshot of Shopify's approval screen. Details: card-notes/8.3.md |
| 8.5 | Portal | merged | main | oliv | On main (19 Dec, c6ac60b, b5ddd27, a3ab71b, 8c0eaad + notes). QA FAIL → fixes → PASS (2645 pass). Shared `<x-editor-layout>` + iPhone 15 frame fitted to the window (≥307px at 1280×800), compact form, linked editing (`data-yc-part`), narrow-screen sheet (inert background). Later cards: a page-level action inside the sheet must re-apply `inert` after a Livewire morph. Details: card-notes/8.5.md |
| 8.4 | Portal | merged | main | oliv | On main (19 Dec, c2b9d04, e524d61 + notes). QA PASS (2667 pass). Shared `<x-template-picker>` (sign-up + Branding), `TemplateCatalog`, staff Industries page, max 3 active templates per industry. Deploy: migrate (industry fields + best_for). 🔑 Check wording of industry examples / Best for lines; supply industry images if wanted (icons for now). Details: card-notes/8.4.md |
| 8.6 | Portal | merged | main | oliv | On main (19 Dec, da8cd9c, 4313a03, 459654f, 677d6fc). QA FAIL ×2 → fixed → PASS (2692 pass). One live Branding phone (wizard + /admin/branding) matching the app: Home header, Sign in (logo, untinted), Product, Cart, App icon/splash; Fashion and Grocery screens; client language + RTL + currency. Details: card-notes/8.6.md |
| 8.7 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; oliv 418d1a0, cf597c2, 1b029ef; app 1a712bd, a33a3b8). QA PASS (2729 pass; app contract 216). `/v1/home` serves `home_layout` (single / per_category); "Top-level categories" + layout choice on wizard and Store details; default stored as null. Deploy: migrate (2 migrations). App fallback for unknown values → M8.1. Details: card-notes/8.7.md |
| 8.8 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; eed3ce5, 812fb36, 9b1595f, eb61df8, 3b6f6d5; app 7aba2f1). QA FAIL ×2 → fixed (2774 pass; Home suites 235 pass after the last fix). Editor follows one Home / tabs (names from categories, gid-first matching), switching keeps drafts, `published_home_layout_mode` pins what shoppers get until the new layout has content; builder rows + gallery + Move up/down; empty state. Deploy: migrate (2027_01_01). Details: card-notes/8.8.md |
| M8.1 | Mobile | merged | main | yottocode-app | On main (19 Dec; f4011c9, d788b37, f2bec76). QA PASS (1443 tests + 138 goldens, analyze unchanged). single: no tab row, no ?category; per_category: tabs in catalog order; unknown → single; Grocery tabs under the search bar. 🔑 Device checks: both themes × both layouts, switch while open, first launch, Grocery header height on small phones. Details: card-notes/M8.1.md |
| 8.9 | Portal | merged | main | oliv | On main (19 Dec; ad541f6, 19e8add, 0b5a3c3, 11ffa8e; 3 view moves landed in docs commit 8bd6087). QA FAIL (accessibility) → fixed (8.9 suites 116 pass). Shared BuildsSections for Home + landing pages, welcome slides as sortable panels, landing settings panel, app-accurate phones with real products. Details: card-notes/8.9.md |
| 8.10 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; 72465d3, b7704da, 28c1835 + notes). QA PASS + follow-up. Push page (audience incl. By language, counters, link picker → `data.link` per push/v1, staff-only JSON, schedule, test send, iOS/Android preview, history); in-app messages stored + `GET /v1/in-app-messages` (contract). Deploy: migrate, swagger, schedule:run every minute. Details: card-notes/8.10.md |
| 8.11 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; 9647a6d, 686e410). QA PASS. Analytics page (GA4 via Firebase), on by default once Firebase is connected, Setup step, `/v1/app-config` `analytics.enabled` (contract), `analytics.json` in the build export, GA4 event spec for M8.2. Details: card-notes/8.11.md |
| M8.2 | Mobile | merged | main | yottocode-app | On main (19 Dec; e95ee68, 8005b92, 7ae6ac1, 217cede, 6263946, e2afe23). QA PASS + follow-up (1607 tests + 160 goldens). GA4 via Firebase, collection off natively until app config says on, 10 events, opaque user id. 🔑 DebugView check on a device (README). Details: card-notes/M8.2.md |
| 8.12 | API | merged | main | oliv + yottocode-app | On main (19 Dec; 71e9bcd … cbda725). QA FAIL ×2 → fixed → PASS (3006 pass). Store's own sign-in (Customer Account API, server-side PKCE exchange, 30-day sessions with server refresh) for new-account stores; own Google/Apple (JWKS-verified) for classic stores, never linked to password accounts; carts never carry a previous shopper. Deploy: migrate (sign_in_settings, unique Apple id, nullable platform_token, carts.buyer_session_hash). 🔑 Real-store checks: CA API discovery, Admin address/order calls, cartBuyerIdentityUpdate with a CA token, Level 2 protected customer data. Details: card-notes/8.12.md |
| M8.3 | Mobile | merged | main | yottocode-app | On main (19 Dec; 3595458, 7e1e446, a527db5, ca65e31, ed776af, cf188f6). QA FAIL (secrets in debug logs) → fixed → PASS (1713 tests + 172 goldens). Sign-in screen from sign-in-options: store page (PKCE, state, nonce, ephemeral), email + Apple/Google on classic stores, none; account screens by sign-in kind; build tool reads sign-in.json. 🔑 Device checks with real Shopify/Google/Apple accounts in card-notes/M8.3.md |
| 8.13 | API | blocked 🔑 | main | oliv + yottocode-app | On hold (Ali, 19 Dec: not now). In-app checkout with our payment providers stays as today. Feasibility notes kept in the card. |
| M8.4 | Mobile | blocked 🔑 | main | yottocode-app | On hold with 8.13 (Ali, 19 Dec). |
| 8.14 | API | blocked 🔑 | main | oliv | On hold (Ali, 19 Dec: not now). The app's own wishlist keeps working; Swym sync and guest wishlist wait. 8.15's back-in-stock / price-drop pushes use the existing wishlist. |
| 8.15 | Portal | blocked 🔑 | main | oliv + yottocode-app | On hold (Ali, 19 Dec: not now). Manual push sending is unchanged. Included in every plan when it resumes. |
| M8.5 | Mobile | blocked 🔑 | main | yottocode-app | On hold with 8.15 (Ali, 19 Dec). |
| M8.6 | Mobile | merged | main | yottocode-app | On main (19 Dec; f79c9b4, 4d9c89e, 8a2f4fb + cleanup). QA PASS + follow-up (1612 tests + 160 goldens). Push destinations in all app states, language re-sent on switch, in-app messages (4 types, branded, once/every open, blocked in welcome + checkout). 🔑 Device checks + full-screen button contrast in card-notes/M8.6.md |
| M8.7 | Mobile | blocked 🔑 | main | yottocode-app | On hold with 8.14 (Ali, 19 Dec). |
| M8.8 | Mobile | merged | main | yottocode-app | On main (19 Dec; b4d7f85, 38d8b18). QA PASS (1449 tests + 144 goldens, analyze 373). App shows everything 8.9 produces; Skip matches its button; product card heart mirrors in Arabic; 12 welcome goldens. Portal differences → 8.16. 🔑 Confirm Skip size; device checks in card-notes/M8.8.md |
| 8.16 | Portal | merged | main | oliv | On main (19 Dec; 22f13d4, e62f11e, 9511534, 8a7ed49). QA FAIL (RTL arrows) → fixed. Welcome, landing and every Grocery Home section drawn like the app (hero, tiles, card, rows, promo, pair, grid), in-app Grocery pill, push/v1 unavailable-landing wording. Details: card-notes/8.16.md |
| 8.17 | Portal | merged | main | oliv | On main (19 Dec; bc4f5ad, 84457f5, 4cb2efa). QA FAIL (phone outline stuck, from 8.8) → fixed (3026 pass). One-line schedule, visibility from the row eye only, compact fields and list rows in every section editor. Not deployed until Ali pushes main. Details: card-notes/8.17.md |
| 9.1 | API | merged | main | oliv + yottocode-app | On main (19 Dec; f06d0f5, 1c54670, c0d30b3, 73846eb, 1c21796, a22fbd1). QA PASS + follow-up (3095 pass). Store markets → `/v1/catalog/countries`, Countries page, payment providers follow currency (session, wallet-pay, Tamara refuse unsupported). Deploy: migrate (country_settings). Details: card-notes/9.1.md |
| M9.1 | Mobile | merged | main | yottocode-app | On main (19 Dec; e94b461, a86299c, 0154732, a22cf0a). QA PASS + follow-up (full app suite green at faa9569: 1845 + 198 goldens). Countries from /v1/catalog/countries, picker, payment-settings driven, no hard-coded AED/Dubai, cart in the picked country. 🔑 Device checks in card-notes/M9.1.md |
| 9.2 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; f17cf0f, 14e76a2). QA FAIL (disallowed language reached Shopify) → fixed (3084 pass). Languages page, en/ar/fr/es/it supported, store asked only in an allowed language. Deploy: migrate (store_languages). Details: card-notes/9.2.md |
| M9.2 | Mobile | merged | main | yottocode-app | On main (19 Dec; 961e290, 1560744). QA PASS. fr/es/it app strings (1,704), dates/prices per locale, allowed-languages picker. 🔑 Native-speaker review of fr/es/it; first launch in fr/es/it on a device. |
| 9.3 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; f8ac626, 2adf0a4, cd5a412). QA FAIL (N+1 country lookups) → fixed (3180 pass). Countries on sections, landing, welcome, in-app, push; served per X-Country; preview country switch; devices v1 `country`. Deploy: migrate (2027_01_12). Details: card-notes/9.3.md |
| M9.3 | Mobile | merged | main | yottocode-app | On main (19 Dec; d010c65, 44c8bd7). QA PASS + follow-up (1888 + 198 goldens). Device sends its country, content reloads on a country switch, welcome cache per country. 🔑 Device checks in card-notes/M9.3.md |
| 9.4 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; 250e5da, fcdb4de, a1a5a76). QA PASS + follow-up. Editing-language switch on every editor, missing counts + dots, copy from default, pictures per language (contracts additive), push title/message per language. Deploy: migrate (2027_01_11). 🔑 Confirm push written per language. Details: card-notes/9.4.md |
| M9.4 | Mobile | merged | main | yottocode-app | On main (19 Dec; ff969db, 3611710, faa9569, 5f7d8b6). QA PASS (1845 + 198 goldens). Pictures per language with fallback, live switch, ratio always from the default image. 🔑 Device check with an Arabic picture set. |
| 9.5 | Portal | merged | main | oliv + yottocode-app | On main (19 Dec; 7c1d3ae, 725fbbb, 84e9d99, bdb2f0b). QA FAIL (Tap/APS start points) → fixed (3178 pass). Show in all/only/except per provider; payment-settings filtered by country; 422 provider_not_available_in_country on session, wallet-pay, Tamara, Tabby, Tap, APS; currency lists only warn; providers shown nowhere flagged. Deploy: migrate (2027_01_13). Details: card-notes/9.5.md |
| M9.5 | Mobile | merged | main | yottocode-app | On main (19 Dec; fc0952d, bb8c122, ee12350). QA FAIL (APS/Tap card refusals) → fixed with backend tap/hash 5f3b2e0 (1888 + 198 goldens). Payment methods follow the server per country; friendly refusals; Tabby currency guard. 🔑 Wallet refusal after sheet approval on a device. |
| 10.1 | Portal | merged | main | oliv | On main (20 Dec; bf7f425, 09dabed). QA PASS. Panel logo 24px, sign-up pages 22px; /subscriptions two columns from 1280px with sticky sign-up panel. Browser check at 1280px+ and on phones. |
| 10.2 | Portal | merged | main | oliv | On main (20 Dec; c9addca, 95e14d4). QA PASS + follow-ups (aria labels, send back only while waiting). Deploy: migrate (store invites). 🔑 Setup page is English only (portal not translated). Browser check /admin/setup store rows. |
| 10.3 | Portal | merged | main | oliv | On main (20 Dec; 1df51b8). QA PASS (1 medium: new-version notice before any submission → follow-up with 10.4). Submit my app replaces auto Ready to publish; Submitted status. Deploy: migrate (app_submissions, ready_to_publish → submitted). |
| 10.4 | Portal | in-progress | main | oliv | eb70596, c3f949d; QA FAIL (reset with one platform live, migration down, lock, approval rule) → fixing. |
| 10.5 | Portal | merged | main | oliv | On main (20 Dec; 93fa0b1, 6793c41, AppsBoard part in ee066d8). QA PASS + follow-ups (stuck counted per status run, joins + index, StaffAlerts::appsStuck). Deploy: migrate (app_stuck_notices, events index); scheduler runs apps:check-stuck 07:00. 🔑 Confirm production MySQL ≥ 8 (window functions). Browser check /admin/apps. |
| 10.6 | Portal | merged | main | oliv | On main (20 Dec; ee066d8, 4ce9ef0, 3d714c1). QA FAIL (request hand-over over staff moves) → fixed → PASS; small follow-ups (request id, file on failed insert). Messages + attachments + digest + Ask for information. Deploy: migrate (client messages tables); queue worker for digests. Browser check /admin/messages. |
| 10.7 | API | merged | main | oliv + yottocode-app | On main (20 Dec; ade8c3e, 98757ae, ea3ee36; app b978b2c). QA PASS + follow-ups (expired session, amount errors, webhook secret required, Stripe guide). PaymentIntent initialize, verify, webhook, reconciler. 🔑 Real Stripe test-mode payment; register the webhook per client. |
| 10.8 | API | in-progress | main | oliv + yottocode-app | ea78e84, 2910d3b; re-QA FAIL on the new switch-method logic → second fix round. |
| M10.1 | Mobile | merged | main | yottocode-app | On main (20 Dec; 3cbb717, c4bd463). QA PASS + follow-ups. Stripe Payment Sheet with Apple/Google Pay, confirm, all error codes; Android FlutterFragmentActivity + AppCompat themes. 🔑 Android build + splash + other payment flows on a device; Apple Pay entitlement per client; 3DS return. |
| M10.2 | Mobile | in-progress | main | yottocode-app | 155aace; QA PASS; follow-up: already-paid answer on every method. 🔑 Device checks in card-notes/M10.2.md; shared deep-link scheme decision. |

## Mobile baseline (24 Nov 2026, Flutter 3.50.1, branch `ms-branch-new`)

- `flutter analyze`: **1 error**: `tokenizeCard` isn't defined on `TapPaymentService` (`lib/Screens/NonBottomBar/Checkout/Add Card Screen/ViewModel/add_card_view_model.dart:80`), which breaks the build. Also 28 warnings and 453 infos; most infos are the Flutter 3.47+ `material.dart` deprecation.
- `flutter test`: 181 passed, 6 failed.
- `flutter pub get` on this SDK rewrites `pubspec.lock`, `analysis_options.yaml` and `macos/.../GeneratedPluginRegistrant.swift`. Expect those in the first mobile commit.
- M1 is marked done, but none of this is fixed yet. The first mobile card fixes the analyzer error and the 6 failing tests before anything else.

## Log
<!-- next-card appends one line per run: date · card · what changed · commit -->
<!-- older lines: card-notes/LOG-archive.md -->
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
2026-11-26 · all · Ali squashed every Week 2/3 card into local `main` (both repos, not pushed) → merged; new cards base on `main` · —
2026-11-26 · plan · Ali: B11 → 3.6, B5 → 3.7 + M3.5, B9 → 3.8, B10 → 3.9 + M3.6, B8 → 3.10 + M3.7; M3.3 split, store part → M3.8 🔑 · —
2026-11-26 · 3.6 · started from main; items 1–2 (reconcile before expiry, APS retryable codes, credential alert, STATUS_COMPLETED fix) running · —
2026-11-26 · M3.3 · started from main; items 1–2 (Inter font, per-client build command) running · —
2026-11-26 · M3.3 · item 1 Inter replaces SF Pro (OFL bundled); item 2 per-client build command + app key/name/scheme from config (969 tests); item 3 running · 94345b7, 9a8cd6e
2026-11-26 · 3.6 · items 1–2: reconcile with PSP before expiry, APS system errors retryable, staff credential alerts, STATUS_COMPLETED fixed (1233 tests); QA running · c8d892c
2026-11-26 · 3.6 · QA FAIL (expired-then-paid gets no order/alert; fail() not atomic; APS SDK flow has no transaction to reconcile; ORD- id sent as fort_id); fix pass running · c8d892c
2026-11-26 · 3.6 · fix pass: pending at cap flagged not expired; paid-on-closed-session places order + alerts; failFromPsp; APS server merchant reference (yc_), 036 = unknown (1250 tests); re-QA running · d9b8117
2026-11-26 · 3.6 · re-QA FAIL (flagged-then-paid gets no order; reopen after order-job failure can double an order; only latest APS attempt checked) → blocked 🔑 · d9b8117
2026-11-26 · 3.7 · started from main (API track moves on while 3.6 waits) · —
2026-11-26 · M3.3 · item 3 crash monitoring (Crashlytics, existing Firebase project); QA running · dce40a0
2026-11-26 · 3.7 · removed default-variant, checkout/create, /v1/pay, webCheckout, dead Storefront methods, shopify_order_* fields, customer-token shim (1163 tests); legacy home/cart/order shapes kept until M3.5; item 3 running · c45ee82
2026-11-26 · M3.3 · QA PASS → review (982 tests); follow-up for 3 non-blocking findings running · dce40a0
2026-11-26 · M3.5 · started from main · —
2026-11-26 · M3.3 · review follow-ups: app starts if Firebase init fails, permission prompts use the client name, stale Client.xcconfig cleaned · 67ebfa0
2026-11-26 · 3.7 · item 3: portal pages + CategorySyncService on the commerce provider, ShopifyStorefrontService reduced to the adapter's HTTP client, checkout widgets on checkout sessions (1173 tests); item 1 rest waits on M3.5 · 0207c3a
2026-11-26 · 3.8 · started from main (3.7 waits on M3.5) · —
2026-11-26 · M3.5 · Home only /v1/home, cart + order status on current shapes, old Home code removed; APS uses the server merchant reference (957 tests) · e9b3ab8, b9420ce
2026-11-26 · 3.7 · app is off the legacy shapes; finishing item 1 (old home endpoint, legacy cart/order resources, drop layout_data) · —
2026-11-26 · M3.5 · no tokens or shopper details in payment logs + guard test (960 tests); QA running · 2cc5e2f
2026-11-26 · plan · added 3.11 + M3.9: Tamara merchant token reaches the app and the app calls Tamara directly (found in M3.5) · —
2026-11-26 · M3.5 · QA FAIL (Home blank when /v1/home has no visible sections; tab/content mismatch on failed switch; dead checkoutUrl; APS records fort id → orphan pending row); fix pass running · 2cc5e2f
2026-11-26 · M3.5 · QA fix pass: "Nothing here yet" Home with retry, failed category switch restores the tab, dead checkoutUrl removed, APS records the server reference (970 tests); re-QA running · 96f1c8e
2026-11-26 · M3.5 · re-QA PASS → review · 96f1c8e
2026-11-26 · 3.8 · Shopify webhook HMAC (routes moved out of the app-key group), https-only older page links, 3-decimal amounts end to end (1221 tests); QA running · 89bfb86, cb904c3
2026-11-26 · 3.7 · item 1 rest: /v1/home-layout, LegacyBlockWriter, layout_data (migration), legacy cart + order-status resources removed (1168 tests); QA running · 502409b
2026-11-26 · M3.5 · follow-up: overtaken Home loads ignored on quick tab switches (973 tests) · 33d2ec8
2026-11-26 · 3.8 · QA PASS → review (Tap amount paths all major units; contract sync to app pending) · cb904c3
2026-11-26 · 3.9 · started from main · —
2026-11-26 · 3.7 · QA PASS → review; follow-up: popular-products chart respects store-down flag · 502409b
2026-11-26 · 3.7 · follow-up: popular-products chart asks a down store once, caches fallback labels 5 min · 70e2ad4
2026-11-26 · 3.9 · wallet-pay endpoint (Tap Apple/Google Pay, APS Apple Pay), wallet contract, public wallet settings (1255 tests); timeout-handling fix then QA · 16594a4, c887539
2026-11-26 · 3.9 · unclear charge outcomes stay pending, retries settle the earlier attempt first; APS web-only Apple Pay fields optional (1272 tests); QA running · fe21e52
2026-11-26 · 3.9 · QA PASS → review; follow-ups running · fe21e52
2026-11-26 · 3.10 · started from main · —
2026-11-26 · M3.6 · started from main (server side in card/3.9-wallet-payments) · —
2026-11-26 · 3.9 · follow-ups: Tap callback finds the right transaction, bounded+paged Tap lookup, 409 session_expiring, 3DS attempt re-checked on retry (1281 tests) · b7e53e5
2026-11-26 · 3.10 · device ↔ customer linking, portal push to customers and segments, push_sends log, devices contract v1 (1206 tests); small fix then QA · 6c72e21
2026-11-26 · 3.10 · legacy user_id removed from device registration (1209 tests); QA running · c9934e2
2026-11-26 · 3.10 · QA PASS → review; follow-ups running · c9934e2
2026-11-26 · 3.11 · started from main · —
2026-11-26 · M3.6 · contracts synced (3.9 checkout v1, 3.8 app-config); wallets through /v1/checkout/wallet-pay, flag removed; currency decimals everywhere (APS KWD ×1000) (997 tests); QA running · 56fa1d8, 04127e5
2026-11-26 · 3.10 · follow-ups: recipient counts in SQL, lazy token batches, cart customer cleared for guests, partial send status, migrations renumbered (1212 tests) · 75a048e
2026-11-26 · M3.6 · QA FAIL (session reuse ignores items/address; switching method after an unclear wallet attempt can double charge; token reused on retry; 500 auto-retried; Google Pay 3 decimals); fix pass running · 04127e5
2026-11-26 · 3.11 · server-side Tamara checkout (initialize hardened, record-payment only accepts the server's Tamara order), public-field audit (Tamara api_token, APS access_code now private), payments v1 contract (1231 tests) · b4f2c69
2026-11-26 · M3.6 · QA fix pass (fingerprinted session reuse, settle old session first, fresh token per tap, 500 not retried, Google Pay 2 decimals) (1008 tests); re-QA running · 7d1b5b8
2026-11-26 · M3.6 · re-QA FAIL (kept wallet session not tied to the shopper; lost on app kill) → blocked 🔑 · 7d1b5b8
2026-11-26 · M3.7 · started from main (server side in card/3.10-customer-push) · —
2026-11-26 · 3.11 · access_code removed from aps/sdk-token answer and error log (1232 tests); QA running · 3b8f38f
2026-11-26 · 3.11 · QA PASS → review (no client-reachable secret left except aps/initialize → B13); follow-up running · 3b8f38f
2026-11-26 · 3.11 · migration clears every client's cached payment-settings on deploy (1234 tests) · 4601eff
2026-11-26 · M3.7 · device registration with the customer token on every sign-in/out/password/push-token change, user_id removed, devices v1 contract (974 tests); QA running · 23366de
2026-11-26 · M3.7 · QA PASS → review · 23366de
2026-11-26 · M3.9 · started from main (server side in card/3.11-tamara-server) · —
2026-11-26 · M3.7 · follow-up: resume errors logged not fatal, device details read retried (978 tests) · 24506c4
2026-11-26 · M3.9 · Tamara checkout through the server, keys and direct Tamara calls removed, APS access_code not read, payments v1 contract (985 tests); QA running · c8e0df4, 6c9b576
2026-11-26 · M3.9 · QA PASS → review (no Tamara credential or direct PSP call left; contract matches 3.11) · 6c9b576
2026-11-26 · M3.9 · follow-ups: checkout_url must be https on tamara.co, clearer retry message, inert instalment tile (988 tests) · caed3d5
2026-11-26 · all · every card is review or blocked 🔑 (3.6, M3.6 need Ali's OK for a fix pass; M3.8 needs store accounts); loop stopped · —
2026-11-26 · 3.6 · 3rd fix pass (A/B/C) → re-QA FAIL (wrong PSP for older attempts, handover race) → 4th pass → QA PASS · 782f96a, b0cdc36
2026-11-26 · M3.6 · 3rd fix pass (wallet session tied to shopper, cleared on sign-out) → QA PASS · 5aee381
2026-11-26 · all · Ali: merge everything into local main. Backend main: 3.7–3.11 + 3.6 squashed, plus merge fixups (1494 tests, 1 known fail) · d54d65e
2026-11-26 · all · App main: M3.3, M3.5, M3.7, M3.9, M3.6 squashed, plus merge fixups (1167 tests, 0 analyzer errors). Nothing pushed · 53497da
2026-11-26 · plan · Ali: backlog B15, B13, B12, B14 → Week 3 API cards 3.12–3.15 (in that order); B16 → M3.10 (+ server part in 3.12) · —
2026-11-26 · 3.12 · started (items 1–2) · —
2026-11-26 · M3.10 · started (items 1–2) · —
2026-11-26 · M3.10 · built (11e2ecc) → QA FAIL (202 on kept session charged again) → fix pass → QA PASS → review · b6390d8
2026-11-26 · 3.12 · built (f5d6288) → QA FAIL (no amount = no check) → fix pass → QA PASS → review · bc8fc3a
2026-11-26 · 3.13 · started on 3.12 (items 1–2); replay fix added as item 4 · —
2026-11-26 · 3.13 · items 1–2: old wallet endpoints + aps/initialize removed, wallet path on 3.6 recordPaid/isSystemError, unknown attempts settled by the reconciler (1559 tests) · 1bc4e86
2026-11-26 · 3.13 · items 3–4: aps/charge removed, Tamara authorise, one payment per checkout (unique index), APS Apple Pay credentials for rechecks (1585 tests); QA running · 3cd683c
2026-11-26 · 3.13 · QA PASS → review (LOWs → backlog B17) · 3cd683c
2026-11-26 · 3.14 · started (items 1–3) · —
2026-11-26 · 3.14 · compliance webhooks, webhook registration, Tap refund currency (1525 tests); removing public refund endpoint before QA · 1820a76
2026-11-26 · 3.14 · QA FAIL (per-client secret could sign for another client on the same domain); fix pass running · ef4e18e
2026-11-27 · 3.14 · fix pass (signature decides the client, domain staff-only + unique, refund guard, replay skip) → QA PASS → review · 7cc427e
2026-11-27 · 3.15 · started (items 1–2) · —
2026-11-27 · 3.15 · store-wide customer search for push, device link needs proof, push_token unique per client (1514 tests); QA running · 273ae74
2026-11-27 · 3.15 · QA PASS → review · 273ae74
2026-11-27 · all · every card is review, merged or blocked 🔑 (M3.8 store accounts); loop stopped · —
2026-11-27 · 3.12–3.15 · merged into local backend main (squash per card, one test fix: APS log test uses sdk-token; 1654 tests, 1 known fail) · cfd73d7
2026-11-27 · M3.10 · merged into local app main with the contract copy synced from backend main (1221 tests, 0 analyzer errors) · b105c3d
2026-11-27 · plan · Ali: B17 → 3.16 (API) + M3.11 (Mobile) · —
2026-11-27 · 3.16 · started (items 1–2) · —
2026-11-27 · M3.11 · started (items 1–2) · —
2026-11-27 · M3.11 · items 1–2: payment_already_used handled, failed server sign-out retried on start/resume (1245 tests); QA running · 7185dbf
2026-11-27 · 3.16 · items 1–2: Tamara authorise only on a payable session (else not taken, flagged payment_not_taken, staff alert), Tap callback field whitelist (1664 tests) · bcfe4ef
2026-11-27 · 3.16 · started (items 3–4) · —
2026-11-27 · M3.11 · QA PASS with 1 MED (sign-out during a token renewal leaves the device linked) + 2 LOW; fix pass running · 7185dbf
2026-11-27 · M3.11 · fix pass: sign-out waits for a renewal in flight, late renewal token revoked, kept-token queue, local sign-out immediate (1251 tests); re-QA running · abb4d83
2026-11-27 · M3.11 · re-QA PASS → review (1 narrow LOW noted) · abb4d83
2026-11-27 · 3.16 · items 3–4: APS callback removed (nothing sends to it), Tap charge data trimmed, OAuth connect clears custom-app secret, custom-app clients get shopify_connected_at (1655 tests); QA running · c73a28b
2026-11-27 · 3.16 · QA PASS → review (LOWs → backlog B18) · c73a28b
2026-11-27 · all · every card is review, merged or blocked 🔑 (M3.8 store accounts); loop stopped · —
2026-11-27 · 3.16 · merged into local backend main (1655 tests, 1 known fail) · 30b200e
2026-11-27 · M3.11 · merged into local app main with the contract copy synced from backend main (1251 tests, 0 analyzer errors) · cb93d2a
2026-11-28 · plan · Ali: Branding without theme names → 3.17; content in each client's languages → 3.18 (API/Portal) + M3.12 (Mobile) · —
2026-11-28 · 3.17 · started (items 1–2) · —
2026-11-28 · 3.18 · started: contract first (contract-keeper) · —
2026-11-28 · 3.17 · items 1–2: one Branding section for clients, theme switch staff-only (server 403), theme names removed from client screens (1657 tests); QA running · c5eff44
2026-11-28 · 3.17 · QA PASS → review (2 LOW: stale docblock fixed, one test relies on hidden-section guard) · c5eff44
2026-11-28 · 3.18 · contract: localized_text is a language-code map; languages endpoint takes any code; fixtures incl. French and Arabic-only clients · d4fea6c
2026-11-28 · 3.18 · started (items 1–2: client languages, served text + migration) · —
2026-11-28 · M3.12 · started (items 1–2) · —
2026-11-28 · M3.12 · items 1–2: contract synced from 3.18, one helper reads the language map (exact → base language → client default → any), RTL by code, picker limited to languages with UI strings (1293 tests); QA running · 67ed644
2026-11-28 · M3.12 · QA PASS (4 LOW); fix pass running: first-launch languages wait/retry, stale doc comment. Re-sync contract after 3.18 settles · 67ed644
2026-11-28 · M3.12 · fix pass: first launch waits up to 2.5 s for client languages, retries on reconnect/resume/Home while unknown; doc comment (1301 tests). Waits for the final 3.18 contract re-sync + short re-QA · 9540687
2026-11-28 · 3.18 · items 1–2: client languages on Tenant (config list en/ar, store sync on connect, staff edit), text served/stored as language maps + data migration, delivery text in app-config (1689 tests) · c899f7f
2026-11-28 · 3.18 · started item 3 (one portal field per client language) + defaults: reconnect fills only an empty set, preview toggles follow client languages · —
2026-11-28 · M3.12 · contract re-synced from 3.18 c899f7f, 1301 tests pass → review · a6ef071
2026-11-28 · 3.18 · item 3: one portal field per client language (own-name labels, default required, RTL per code), store details + previews follow client languages, reconnect fills only an empty set (1705 tests); QA running · caa697f
2026-11-28 · 3.18 · QA PASS with 1 MED (hidden-language text can't be cleared and blocks saving) + 2 LOW; fix pass running · caa697f
2026-11-28 · 3.18 · fix pass: empty visible inputs clear hidden-language text, legacy text under the default language, default-language hint on the Client form (1708 tests); re-QA running · de9f9af
2026-11-28 · 3.18 · re-QA PASS → review (1 LOW for Ali: hidden-language text dropped on save) · de9f9af
2026-12-04 · 3.17 · merged into local backend main · 65b0cfa
2026-12-04 · 3.18 · merged into local backend main over 3.17 (intro texts: 3.17 wording + 3.18 language note); 1710 tests, 1 known fail · d6d620b
2026-12-04 · M3.12 · merged into local app main with the contract synced from backend main (1301 tests, 0 analyzer errors) · 787eb2c
2026-12-04 · plan · Ali: images as paths + missing-file state → 3.19 · —
2026-12-04 · 3.19 · started (items 1–2) · —
2026-12-04 · 3.19 · items 1–2: images stored as paths, URLs built at serve time, migration converts old addresses, missing files load empty with a note + preview placeholder; app-config payment image now a full URL (1723 tests); QA running · 83da27c
2026-12-04 · 3.19 · QA FAIL: 1 MED (preset editor saves the missing-image flag into layout_json) + LOWs (toPath path-traversal throw, query strings); fix pass running · 83da27c
2026-12-04 · 3.19 · fix pass: missing-image marks moved out of form data on every page (trait), traversal-safe toPath, query strings and sub-paths handled (1725 tests); re-QA running · 3ea92ff
2026-12-04 · 3.19 · re-QA PASS → merged into local backend main (1725 tests, 1 known fail) · ae1fbab
2026-12-04 · plan · Ali: Firebase push (replace OneSignal, staff keys) → 3.20 + M3.13; event landing pages → 3.21 + M3.14 · —
2026-12-04 · 3.20 · started (items 1–2) · —
2026-12-04 · 3.21 · started: contract first (contract-keeper) · —
2026-12-04 · 3.21 · contract: landing-pages/v1 (page, products, errors), catalog product schemas written down, landing_page link type · 388f181
2026-12-04 · 3.21 · started items 2–3 (API + portal); defaults: one chip per dimension, widgets = home types minus announcement bar/hero (max 6), hero ratio for the banner, scope dropped from the response · —
2026-12-04 · M3.14 · started (items 1–2) · —
2026-12-04 · 3.20 · items 1–2: staff-only Firebase section (encrypted key + app files, test push), FCM HTTP v1 sending with batches and token cleanup, OneSignal removed, devices/v1 provider firebase only (1751 tests) · e337768
2026-12-04 · 3.20 · started item 3 (export Firebase files for builds) · —
2026-12-04 · M3.13 · started (items 1–2) · —
2026-12-04 · plan · Ali: no template choice at sign-up, template change optional under Branding → 3.22 · —
2026-12-04 · 3.22 · started (items 1–2) · —
2026-12-04 · 3.20 · item 3: client:firebase-files command (refuses git dirs, 0600) + staff zip download (1759 tests); QA running · 7239376
2026-12-04 · 3.20 · QA FAIL: MED uploaded Firebase key left in livewire-tmp as plain text; MED batch timeout > retry_after; 2 LOW; fix pass running (+ CLAUDE.md push line) · 7239376
2026-12-04 · M3.14 · items 1–2: landing page screen (banner + CTA, widgets, chips, paged grid, all states, both themes, RTL, push/deep links), contract synced from 3.21 388f181 (1373 tests); waits for final 3.21 contract, then QA · be08b8b
2026-12-04 · 3.22 · items 1–2: template step removed from sign-up (5 steps), Branding = brand section + collapsed App template (Template N labels, change with confirm; owner/admin or staff) (1720 tests); QA running · a342d4e
2026-12-04 · 3.21 · API: model, publisher, both endpoints, LinkPicker + push picker, scope dropped, widget rules (1829 tests); resumed for banner ratio + push link format · 96069a8
2026-12-04 · M3.13 · items 1–2: firebase_messaging replaces OneSignal (token registrar, taps, Android channel), per-client Firebase files swapped in at build and restored (1341 tests); QA running; Xcode OneSignal extension/app group/Podfile clean-up listed for Ali · 95044b5
2026-12-04 · 3.20 · fix pass: temp uploads deleted, batches finish under retry_after with idempotent finish(), inline sends always finish, Firebase no-secrets tests (1768 tests); re-QA running · 2253d1a
2026-12-04 · 3.22 · QA FAIL: MED staff onboarding funnel still counts a 'Pick a theme' step; 4 LOW; fix pass running · a342d4e
2026-12-04 · 3.21 · banner at the theme's banner ratio, push link as JSON string under link (1829 tests); portal step (sidebar list + editor + preview) started · d1ce6a0
2026-12-04 · M3.14 · contract re-synced from 3.21 d1ce6a0; landing goldens to regenerate for the banner ratio · dbad4da
2026-12-04 · M3.13 · QA FAIL: HIGH iOS UIScene lifecycle means firebase_messaging never initialises (no APNs/FCM token, launch taps hang); 2 LOW; fix pass running. iOS OneSignal extension/app group/Podfile.lock left for Ali · 95044b5
2026-12-04 · M3.14 · goldens regenerated for the banner ratio, scope ignored (1375 tests); QA running · 07dc1de
2026-12-04 · 3.20 · re-QA PASS → merged into local backend main (1768 tests, 1 known fail); CLAUDE.md push line updated · 7ff29d2
2026-12-04 · 3.22 · fix pass: staff funnel without the theme step, brand colours on template previews, Template N badge in the header (1724 tests); re-QA running · a69f7ca
2026-12-04 · M3.14 · QA PASS with 2 MED state gaps (paging spinner, skeleton after 422) + LOWs; fix pass running before merge · 07dc1de
2026-12-04 · M3.13 · fix pass: iOS keeps UIScene; AppDelegate runs the plugin's missed launch setup via a push_launch channel, 10 s guards, guard test; build tool restore safety; early foreground banners queued (1357 tests); re-QA running; iOS device check 🔑 · 119324a
2026-12-04 · M3.14 · fix pass: paging spinner and 422 skeleton fixed, refresh snackbar, chip tap targets ≥48, stale-answer test (1385 tests) → review, waits for 3.21 · 8cac0b4
2026-12-04 · 3.22 · re-QA PASS → merged into local backend main (1767 tests, 1 known fail) · d01291f
2026-12-04 · M3.13 · re-QA FAIL: iOS cold-start tap still lost (plugin never sees the launch response, so getInitialMessage returns null); 2 LOW; second fix pass running · 119324a
2026-12-04 · 3.21 · portal: Landing pages list + editor + preview in the Storefront sidebar group, start() for title+link creation, link-change warning, shared preview partial (1843 tests); QA running on the whole card · 72ce1cd
2026-12-04 · M3.13 · second fix pass: launch tap handed to the plugin after setup (getInitialMessage returns it), platform handlers installed before start, restore keeps HEAD (1358 tests); re-QA running · fe997a5
2026-12-04 · M3.13 · re-QA PASS (iOS device check 🔑) → merged into local app main with the contract synced; app CLAUDE.md push line updated · bbc0b27
2026-12-04 · 3.21 · QA PASS → merged into local backend main (push test ported to Firebase, dateTime dates; 1885 tests, 1 known fail) · 000d1e0
2026-12-04 · M3.14 · merged into local app main with the contract synced from backend main (1442 tests, 0 analyzer errors) · dbb3661
2026-12-05 23:05 · M4.1 · bundled fonts in test config, CI Flutter 3.50.1, 123 goldens regenerated (1444 pass); QA running · 543739c
2026-12-05 23:10 · 4.1 · paid-twice check on every paid payment, Tamara amount_mismatch drop alert, 402 text, APS phrase optional (1893 tests); QA running · 0ac438c
2026-12-05 23:20 · M4.1 · QA PASS → merged (on main) · 543739c
2026-12-05 23:17 · 4.1 · QA PASS → merged (on main); 1 LOW wording note · 0ac438c
2026-12-05 23:17 · M4.2 · per-client icon + splash in build_client.sh, YottoCode defaults, oliv/store-icon removed (1467 tests); QA running · 661669c
2026-12-05 23:17 · M4.2 · QA PASS → merged (on main); 2 LOW restore edge cases noted · 661669c
2026-12-05 23:22 · M4.3 · renewal re-checks sign-out after saveSession, late token queued for server logout, race test (1468 tests); QA running · 952c962
2026-12-05 23:24 · M4.3 · QA FAIL: late token can stay in the header if the renewal write lands mid sign-out; fix pass running · 952c962
2026-12-05 23:27 · M4.3 · fix pass: renewed token activated only if no sign-out started, header re-cleared after sign-out delete, mid-sign-out test (1469 tests); re-QA running · e594b63
2026-12-05 23:28 · 4.2 · Test connection for Tabby/Tamara/Tap/APS (service + Filament action, 37 tests, 1930 pass); QA running · 9e902b3
2026-12-05 23:29 · M4.3 · re-QA PASS → merged (on main); 1 LOW race noted · e594b63
2026-12-05 23:39 · 4.2 · QA PASS → merged (on main); LOW fixes 5e437ec, 1934 tests · 5e437ec
2026-12-06 00:00 · 4.3 · finished interrupted run: Redis-ready cache/queue/locks, onOneServer, public disk on R2 by config, CardBrand logo disk fix (1942 pass); QA PASS → merged (on main) · fee251c
2026-12-06 09:50 · M5.1 · CI test job runs `--exclude-tags golden`; golden run documented in CLAUDE.md (goldens were already tagged); QA PASS → merged (on main) · ef2c23b
2026-12-06 10:15 · 5.1 · staff-only App icon and splash section (PNG checks, paths on public disk) + client:app-assets export (1958 pass); QA PASS → merged (on main) · 7c70a67, 31735e3
2026-12-06 10:25 · 5.1 · LOW fixes: cleanup deletes only the client's own app-assets files; folder removed when the client is deleted (1960 pass) · e8f663c
2026-12-06 11:05 · M5.2 · build exports/uses portal icon+splash (--backend / app_assets), waits for child on stop, safe killed-build recovery; QA PASS + fix pass (1364 pass) → merged (on main) · f7118f8, 3d043fb
2026-12-06 11:40 · M5.2 · re-review PASS of 3d043fb; MEDIUM follow-up: a pre-build hand edit is kept aside when a killed build's file is at HEAD (98 tool tests) · 0a9d736
2026-12-06 11:55 · 5.2 · Test payment for Tabby/Tamara/Tap/APS (payment_test_runs, status page); QA FAIL (live Tabby key not refused) → fix pass, checked by the orchestrator (27 tests, 1987 pass) → merged (on main) · eb0230f, e15d550
2026-12-06 10:19 · 5.3 · app status (enum, AppStatusChanger, staff-only Client form section, "Your app" on client Overview) + queued owner email in client language (1999 pass); QA PASS → merged (on main) · 114bd68
2026-12-06 10:55 · 5.4 · Ready to publish checklist on client Overview + staff Client form (PublishChecklist, connection_tested_at), auto Setting up → Ready to publish after watched saves, staff notified once; QA PASS, LOW fix (errors reported, never break the save) (2024 pass) → merged (on main) · aa44540, 2ba5359
2026-12-06 11:20 · 5.5 · Setup guides (Guide enum + /admin/guides, field names from PaymentGatewayType, links on Payments/Home screen/Overview/Client form/onboarding Shopify step, screenshot placeholders); QA PASS, LOW fix: Tamara field labelled Notification Token (2056 pass) → merged (on main) · f9e4b0c, 34f92d9
2026-12-06 18:35 · 6.1 · items 1–2: client icon/splash upload on Branding, splash square ≥960 px, Ready to publish needs valid files, icon background = accent (2071 pass); item 3 running · dd7aae3
2026-12-06 18:35 · M6.3 · OneSignal extension target, Podfile block, app group removed; simulator build OK (1365 pass); QA running · 6a5eafb
2026-12-06 18:38 · M6.3 · QA PASS → merged (on main) · 6a5eafb
2026-12-06 18:42 · 6.1 · item 3: client:app-assets always complete (accent as icon background) or fails with reasons (2075 pass); QA running · 9c94450
2026-12-06 18:47 · 6.1 · QA FAIL: Branding save accepts a crafted path to another client's file; fix pass running · 9c94450
2026-12-06 18:59 · 6.1 · fix: icon/splash paths must be the client's own (save, checklist, export; 2085 pass); re-QA PASS → merged (on main) · 9c254b5
2026-12-06 19:20 · 6.2 · items 1–2: needs-your-action clients on staff attention list, app status kept out of API (test); status emails name YOTTOCODE_SUPPORT_EMAIL + reply-to · 3c57822, 237b0cc
2026-12-06 19:20 · M6.1 · client builds stop without portal icon/splash; portal wins over client config; `--demo` keeps defaults; QA running · 2f5ca9f (app)
2026-12-06 19:35 · M6.1 · QA PASS → merged; backend LOW: client:app-assets keeps the earlier export when the client is missing / folder can't be made · 2f5ca9f (app)
2026-12-06 19:55 · 6.2 · items 3–4: Ready to publish needs a live-key Test connection pass + name/email/phone; Stripe/PayPal/Telr can't be added (saved ones work); QA running · 09753e9, 6fbc00b
2026-12-06 20:05 · 6.2 · QA PASS → merged; LOW fixes sent (Tabby/Tap pk_test_ check, empty YOTTOCODE_SUPPORT_EMAIL, provider-change test) + 6.1 export clears old files on every failure · 6fbc00b
2026-12-06 20:40 · 6.3 · items 1–2: APS sha_response_phrase removed (saved ones ignored); shopify_client_secret encrypted + migration (2127 pass) · 1bd1353, 0b287da, 42a2468
2026-12-06 21:55 · 6.3 · items 3–4: reconnect Shopify from Store details (owner) / Client form (staff), one OAuth flow, back to the portal; accepted decisions recorded; QA PASS → merged (2144 pass) · 6944c46
2026-12-06 23:10 · 6.4 · items 1–2: old JSON layout export + fallback removed; payment secrets only for owner and staff (admins: locked fields, keys never sent, can't add a provider) (2151 pass) · 8d5ddef, 8c1c585
2026-12-06 23:35 · 6.4 · item 3: client sidebar Users → Team (staff keep Users; onboarding Theme page already gone in 3.22); QA PASS → merged (2153 pass) · 928d781
2026-12-07 00:30 · 6.5 · contract theme v1.3 (section_gap, font_weights, color_roles; synced to app); staff Design system page + defaults (seeder + migration); QA PASS → merged (2180 pass) · e274eeb, 108ed8f, 1bc5f0b
2026-12-07 00:55 · 6.5 · QA fixes: ThemeSeeder only adds missing themes/keys, save() re-checks staff, migration clears cached /v1/home (697 targeted pass) · 0e43101
2026-12-07 · plan · Ali: registration → Stripe payment → onboarding has gaps (link only on success page, no emails, no payment check, no tests) → 6.8, before 6.7 · —
2026-12-07 03:30 · M6.2 · role colours/weights on tabs, chips, prices, buttons; tolerant v1.3 parsing + 23 tests; QA FAIL → fixes → CTA font regression fixed; QA PASS → merged (1530 pass) · 64bd766, dd9bf98, 84a3697, 3c90107, 2a945c8
2026-12-07 03:40 · 6.6 · Store details danger zone + staff Client form reset, holding page, saves refused while pending; QA PASS; fixes: no re-run after commit, webhooks re-registered on failure, stale-job skip, connectionColumns() → merged (2214 pass) · 55ca800, 514380a, bfd150e
2026-12-07 03:56 · 6.8 · items 1–2: onboarding only after Stripe confirms payment (success page states, confirming-payment page), welcome email once, portal sign-in resumes onboarding; fixed Tenant email/phone/website not fillable; webhook 500 on failed activation (2242 pass) · 2c84dcd
2026-12-07 04:34 · 6.8 · emails (receipt, failed, cancelled), each Stripe event once, end-to-end sign-up test; QA FAIL (abandoned sign-up could onboard) → one rule mayOnboard(), never-paid owners held from portal, sign-up hardening, signed payment URL; logout fix; QA PASS → merged (2285 pass) · 3fee9e6, 130fe64, 7da759b, 4df81f7
2026-12-07 04:41 · 6.7 · launch checklist (9 sections); QA FAIL (app-key check case-insensitive, stale rollback step, scopes note, 7 missing lines) → fixed; verified → merged · 07d3105, 06c9d3e
2026-12-07 12:03 · decisions · Ali: deploy restarts queue workers + customer scopes (done, d65f653); failed renewal keeps the app 7 days → 6.9; billing support address stays info@yottocode.com; PNG email logo → 6.9; design values per client from the theme, pulled at build time (no app-wide 500/600 choice) → 6.9 item 3 + M6.4; Ali sets production Shopify scopes and Stripe settings · d65f653
2026-12-07 12:19 · 6.9 · items 1–2: 7-day grace after the first failed renewal (app API serves past-due clients until then; email gives the stop date; Overview shows days left); PNG logo in the email header (2303 pass) · 7970f95, d54be5e
2026-12-07 12:35 · decisions · Ali: active client wins a shared shop's webhooks over a client in billing grace; no block needed · —
2026-12-07 12:36 · 6.9 · Shopify webhooks reach in-grace clients; old logo removed; client:app-assets writes theme.json (= /v1/home theme); QA PASS → merged; MED fix (suspension vs Stripe events) running · b661da9, 6002266, 2f5bcd6
2026-12-07 12:48 · M6.4 · client builds bake the client's theme from the portal export as the starting theme; QA PASS → merged; LOW fix (report theme + icon problems together) running · 7314d23, e27dcaa
2026-12-07 12:55 · 6.9 · QA fixes: Stripe events never lift a suspension (CLIENT_TRANSITIONS), Overview cache cleared on status change, Client form shows every status and only allows suspend/resume; re-review PASS (2336 pass) · 0c02ccd, f1bd7c0
2026-12-11 23:20 · 6.10 · owner signed in at sign-up; QA PASS with MED (throttle keyed by user once signed in) → IP-keyed limiter, clean session swap, login after try/catch; re-verified → merged · 43fb04c, 45c4bdf
2026-12-11 23:50 · 6.14 · shared phone frame, previews drawn from theme at app width; QA PASS; dead PNG and unused see_all word removed → merged · 95ae627, 29c626f
2026-12-12 02:10 · 6.11 · wizard descriptions + live previews; QA FAIL (portal CSS cascade) → fixed, re-review PASS; arrows hidden until JS via the hidden attribute → merged · 645cb0e, 678db86, 72fb532
2026-12-12 03:05 · 6.12 · plain category wording + info icon + same wording in the portal; QA PASS with 2 MED wording findings → fixed → merged · b9e9e82, 2468d45
2026-12-12 04:10 · 6.13 · industry + template wizard step, starter templates, filled Home; QA FAIL → fixes (template required, failure error, one vocabulary, columns-only migration); re-review PASS → merged · f0f5318…598da02
2026-12-12 04:35 · 6.15 · welcome preview follows the slide being edited; QA PASS → merged · ab1fa4d
2026-12-12 05:05 · 6.16 · edit categories in the portal, the app writes the Shopify menu; QA PASS + fixes (paged menu lookup, save lock, friendly failures, reconnect message, tamper-safe), re-review PASS; pagination cap + lock TTL → merged · 04ee0a0, 3fe2d26
2026-12-14 19:20 · 7.1 · prices per plan + country, AE default, Plan picker on staff pricing; QA FAIL (cents truncated) → fixed (rounding, per-plan yearly saving, one pricing query); re-review PASS → merged · 44f24e7, c6bb312
2026-12-14 20:05 · 7.2 · one-time extras (sign-up + Extras page with Stripe payment mode), add-on types, addons.price dropped, yearly add-on linking fixed; QA PASS + 2 LOW fixes, re-review PASS → merged · 971abba, f69064d, ac163b9, 5743b9a
2026-12-14 21:30 · 7.3 · three-plan sign-up page from Figma, slug links, plan checks; QA FAIL (stored د.إ shown as currency) → one currency label + backfill fixes; re-review PASS (also 7.2 follow-up) → merged · 4a9b4c2, 43707a7, b03f801, beb63da
2026-12-14 22:15 · 7.4 · PlansSeeder for prod (3 plans, extras, on-request add-ons, AE only), dropped unused packages.price and Stripe price ids, add-on sort order; QA PASS + 3 small fixes verified → merged · 1997cbd, 2e74315, aa05152, df67553
2026-12-19 04:10 · 8.1 · starter templates shipped by migration, empty-state message + staff alert, tests; QA PASS → merged · 93a2694
2026-12-19 05:45 · 8.2 · Setup page first, one checklist, portal lock while Setting up, wizard icon/splash, Firebase invite step; QA PASS + 2 follow-ups (memo, PNG check, queries) → merged · 6a0a4e4, 3f3238d, 3a15fec, 88e3c83
2026-12-19 06:40 · 8.3 · Shopify connect explains checks and errors, Try again on every failed return, scope check confirmed with Shopify; QA PASS + canonical-shop fix → merged · a58c900, 7b09dff, aa44d9b
2026-12-19 07:50 · 8.5 · shared editor layout, real phone frame fitted to the window, compact form, linked editing, preview sheet on small screens; QA FAIL (preset editor, focus trap, step names, empty preview) → fixed → PASS → merged · c6ac60b, b5ddd27, a3ab71b, 8c0eaad
2026-12-19 08:40 · 8.4 · industry and template picker shared by sign-up and Branding, staff Industries page, 3-template limit; QA PASS + follow-up (preview region, picker state, seeder limit, cache test) → merged · c2b9d04, 050f974, e524d61
2026-12-19 11:00 · 8.6 · live Branding phone on wizard + Branding page, five views drawn from the app (Fashion + Grocery), colour links; QA FAIL (logo tint, Grocery screens; then basket header, stepper, description) → fixed → PASS → merged · da8cd9c, 4313a03, 459654f, 677d6fc
2026-12-19 12:00 · 8.7 · home_layout contract (both repos), Top-level categories naming + examples, one-Home-or-tabs choice with live phone; QA PASS + follow-up (hint, Arabic tiles, setup rule, default as null) → merged · 418d1a0, cf597c2, 1b029ef; app 1a712bd, a33a3b8
2026-12-19 12:40 · 8.14, M8.7 · put on hold by Ali (wishlist sync + guest wishlist); existing wishlist unchanged
2026-12-19 12:50 · 8.13, M8.4 · put on hold by Ali (Shopify checkout in the app); in-app checkout unchanged
2026-12-19 14:00 · 8.8 · Home editor follows the layout choice, draft switching with a publish pin, builder (rows, gallery, move up/down), empty state; QA FAIL ×2 (hidden tabs, gid matching, keyboard; then un-hiding migration) → fixed → merged · eed3ce5, 812fb36, 9b1595f, eb61df8, 3b6f6d5
2026-12-19 14:15 · M8.1 · app follows home_layout (one Home or tabs), unknown → single, Grocery tabs design, 8 goldens; QA PASS + follow-up (wait for categories, keep first answer, dead code) → merged · f4011c9, d788b37, f2bec76
2026-12-19 14:30 · 8.15, M8.5 · put on hold by Ali (automated pushes); manual pushes unchanged
2026-12-19 15:00 · 8.9 · welcome screens + landing pages on the new layout, shared section builder, app-accurate phones; QA FAIL (hover-only help) → fixed → merged · ad541f6, 19e8add, 11ffa8e
2026-12-19 15:00 · tooling · ParaTest added (suite ~1 min), agents use --parallel; test cleanup + per-process test storage in progress · e71efc6, edabf2b
2026-12-19 15:25 · M8.8 · app honours 8.9 editor output (order, hidden, cap), Skip size, RTL heart, welcome goldens; QA PASS → merged · b4d7f85, 38d8b18
2026-12-19 15:35 · tooling · 16 low-value tests removed, 8 slimmed; every test process gets its own storage folder (two parallel runs both green) · 88e0c4d..1b6bf7c
2026-12-19 16:00 · 8.11 · Analytics page, Setup step, app-config analytics, build export, event spec; QA PASS (spec corrected) → merged · 9647a6d, 686e410
2026-12-19 16:25 · 8.10 · push page + in-app messages (stored, served, branded preview), contracts push/v1 + in-app-messages/v1; QA PASS + follow-up (chunkById, http(s) links, picture shape, file cleanup, languages) → merged · 72465d3, b7704da, 28c1835
2026-12-19 16:55 · M8.2 · app analytics (gate, 10 GA4 events, build tool), contract sync; QA PASS + follow-up (server quantities, silent merge, item_category, product ids, empty lists) → merged · 217cede, e2afe23
2026-12-19 17:05 · M8.6 · push destinations + in-app messages in the app; QA PASS + follow-up (resume after session refresh, no show in background, latest load wins, dead checkout screens removed) → merged · f79c9b4, 4d9c89e, 8a2f4fb
2026-12-19 17:15 · 8.12 · sign-in: store login (Customer Account API) + own Google/Apple on classic stores, portal page + Setup step; QA FAIL ×2 (pre-hijack, cart privacy, session lifetime; then deletion, lock, renew) → fixed → PASS → merged · b811d28, 9e74368, 3e63f86, 2ab0855, e696a48, 961e02f, cbda725
2026-12-19 17:20 · 8.16 · portal previews follow the app (welcome, landing, every Grocery Home section, in-app pill); QA FAIL (Arabic arrows) → fixed → merged · 22f13d4, e62f11e, 9511534, 8a7ed49
2026-12-19 18:00 · M8.3 · app sign-in (store page, Google, Apple), account screens, build config; QA FAIL (debug logs) → fixed → PASS; backend follow-ups wired → merged · 7e1e446, ca65e31, ed776af, cf188f6
2026-12-19 18:30 · 8.17 · compact section editing (one-line schedule, eye-only visibility, compact rows); QA FAIL (phone outline not following opened row, from 8.8) → fixed → merged · bc4f5ad, 4cb2efa
2026-12-19 19:40 · 9.2 · Languages page, fr/es/it supported, allowed set everywhere; QA FAIL (Accept-Language vs allowed set) → fixed → merged · f17cf0f, 14e76a2
2026-12-19 20:00 · 9.1 · countries and currencies from Shopify Markets, Countries page, providers follow currency; QA PASS + follow-up (charge-step currency checks, wallet map, upsert, 503 split, hasConnectedStore) → merged · f06d0f5, 1c54670, c0d30b3, 73846eb, 1c21796, a22fbd1
2026-12-19 20:30 · 9.4 · editing one language at a time, missing translations, copy from default, pictures per language, push per language; QA PASS + follow-up (regional double push, welcome picture rule, landing banner message, default-language key) → merged · 250e5da, a1a5a76
2026-12-19 20:40 · M9.1 · countries from the store in the app; QA PASS + follow-up (Tabby address, no invented city, cart country, decimals) → merged · 0154732, a22cf0a
2026-12-19 20:40 · M9.2 · French, Spanish, Italian in the app; QA PASS → merged · 961e290, 1560744
2026-12-19 20:50 · M9.4 · pictures per language in the app; QA PASS + ratio fix → merged · faa9569, 5f7d8b6
2026-12-19 21:00 · 9.5 · payment providers per country (merchant-chosen), currency lists as warnings; QA FAIL (Tap/APS) → fixed → merged · 7c1d3ae, 84e9d99, bdb2f0b
2026-12-19 21:10 · 9.3 · country targeting for content and push, portal pickers, preview country switch; QA FAIL (N+1) → request memo → merged · f8ac626, 2adf0a4, cd5a412
2026-12-19 21:20 · M9.3 · app sends the country, reloads content on a switch; QA PASS + follow-up → merged · d010c65, 44c8bd7
2026-12-19 21:20 · M9.5 · payment providers per country in the app; QA FAIL (card refusals; backend tap/hash gap) → fixed → merged · bb8c122, ee12350; backend 5f3b2e0
2026-12-20 01:00 · 10.1 · smaller logos, /subscriptions plans left + sticky sign-up right; QA PASS → merged · bf7f425, 09dabed
2026-12-20 01:30 · 10.2 · App store accounts Setup step, invites + staff accept; QA PASS + follow-ups → merged · c9addca, 95e14d4
2026-12-20 01:20 · 10.7 · Stripe for shoppers on the server; QA PASS + follow-ups → merged · ade8c3e, 98757ae, ea3ee36
2026-12-20 01:25 · 10.3 · Submit my app, app_submissions, Submitted status; QA PASS (medium follow-up queued) → merged · 1df51b8
2026-12-20 02:00 · M10.1 · Stripe Payment Sheet in the app; QA PASS → merged · 3cbb717
2026-12-20 02:00 · 10.8 · PayPal server; QA FAIL (webhook verification body, cancel vs other methods) → fixing · ea78e84
2026-12-20 03:00 · 10.5 · staff Apps page, tiles, stuck bell; QA PASS + follow-ups → merged · 93fa0b1, 6793c41
2026-12-20 03:30 · 10.6 · Messages and information requests; QA FAIL → fixed → PASS → merged · ee066d8, 4ce9ef0, 3d714c1
