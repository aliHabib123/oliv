# YottoCode launch checklist

Card 6.7. Every pre-deploy and pre-launch action collected from `ROADMAP_STATUS.md` and `documentation/card-notes/`, in one place. Each line names where to do it and the card(s) it came from. Secrets are referred to by env var name only.

Sections run roughly in this order: security, Shopify app, payment sandboxes, Stripe billing, email, deploy, store accounts, real-phone pass. Open questions are at the end.

## 1. Security

- [ ] Rotate the old Storefront access token that is still in the mobile app's git history, in the Shopify admin of the store it belongs to (Settings → Apps → the headless/Storefront app) [M2.1]
- [ ] Rotate every client's Tamara API token in the Tamara partner portal, then paste the new one into the client's Tamara provider in the portal (Payments) [3.11]
- [ ] Ask APS for new access codes for every client's APS account (card and Apple Pay access codes), then update them in the portal (Payments) [3.11]
- [ ] In each APS back-office: Integration settings → Transaction Feedback URL: clear any URL pointing at the removed `/v1/payments/aps/callback` [3.16]
- [ ] Production `.env`: `APP_KEY` stays exactly the same as today (payment credentials, Shopify secrets and Firebase keys are encrypted with it; a new key makes them unreadable) [6.3]
- [ ] Production `.env`: `APP_ENV=production` and `APP_DEBUG=false` (production also gets the stricter sign-up password rules) [6.8]
- [ ] Production `.env`: leave `TRACKING_OVERRIDE_SECRET` empty (the tracking-status override stays off) [S1]
- [ ] Production `.env`: remove every `ONESIGNAL_*` line [3.20]
- [ ] Production DB: check that every client's `app_key` is a lowercase UUID (`SELECT id, app_key FROM tenants WHERE app_key <> LOWER(app_key) OR app_key NOT REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'` returns nothing; the `LOWER` check is needed because the case-insensitive collation lets `REGEXP` pass uppercase keys) [S1]
- [ ] Production DB: check that no two active clients share a Shopify shop domain [3.14]
- [ ] Every switched-on payment provider has its webhook secret filled in the portal (Tamara Notification Token, Tabby and Tap Secret Key), because PSP webhooks now fail closed and are refused without one [3.5]

## 2. Shopify app settings

- [ ] Shopify Partner dashboard → YottoCode app → Configuration → Compliance webhooks: `{APP_URL}/api/webhooks/shopify/customers/data_request`, `.../customers/redact`, `.../shop/redact` (see `SHOPIFY_COMPLIANCE.md`) [3.14]
- [ ] Partner dashboard → API access → Protected customer data: request access for name, email, phone and address (order status 404s without it; push customer search needs it) [S1, 3.15]
- [ ] Partner dashboard → app scopes: add `read_customers` and `write_customers` (needed for push customer search and `customerRequestDataErasure` on account delete) [2.4, 3.14, 3.15]
- [ ] Production `.env`: `SHOPIFY_APP_SCOPES` includes `read_customers,write_customers` (`.env.example` and the config default now include both, d65f653) [2.4, 3.15]
- [ ] Storefront API token per store has `unauthenticated_read_customers` and `unauthenticated_write_customers` (shopper sign-up, login, addresses) [2.4]
- [ ] After the scope change, each connected store re-approves the app (reconnect from Store details or the staff Client form) [3.15, 6.3]
- [ ] Production `.env`: `SHOPIFY_APP_CLIENT_ID`, `SHOPIFY_APP_CLIENT_SECRET` (signs every Shopify webhook), `SHOPIFY_API_VERSION` (2025-10, same as the compliance webhook version) [3.8, 3.14]
- [ ] Each grocery store: Shopify admin → Settings → Custom data → product/variant metafields `custom.origin` and `custom.pack_size`: turn on Storefront API access [2.1]
- [ ] Each store: products are published to the app's sales channel (guide on the onboarding Shopify step) [5.5]
- [ ] On a live store: check CartLine id format, quoted order-name search, `sourceIdentifier` on orderCreate, `search(query:"*")` returns everything, unpublished language/country falls back [2.1]
- [ ] On a live store: push customer search by prefix and `defaultEmailAddress` work in the portal Send push page [3.15]

## 3. Payment providers: sandbox checks

Run each provider's portal **Test connection** and **Test payment** first (Payments → provider row), then the app checkout.

### Tabby
- [ ] Tabby merchant dashboard: webhook URL `{APP_URL}/api/webhooks/tabby` registered (also needed for Test payment) [3.5, 5.2]
- [ ] Webhook signature: the real Tabby auth header matches what we check [3.8]
- [ ] Sandbox keys start `sk_test_` / `pk_test_` (the Test Mode check relies on it) [4.2, 6.2]
- [ ] Test buyer `otp.success@tabby.ai` + test phone accepted, or an OTP/test phone needed; minimum amount; KWD [5.2]
- [ ] Status mapping from 2.4 matches real answers [2.4, 3.6]
- [ ] A Tabby payment id already used on another checkout shows the "already used" message in the app (en/ar), bag kept [M3.11]

### Tamara
- [ ] Tamara partner portal: notification URL `{APP_URL}/api/webhooks/tamara`; Notification Token copied to the portal [3.5, 5.5]
- [ ] Webhook signature: HMAC header vs `tamaraToken` JWT (affects real webhooks too) [3.8, 5.2]
- [ ] Authorise response: statuses, `authorized_amount`, a repeated authorise call [3.13]
- [ ] Status mapping: `on_hold`, `authorise_pending`, `updated`, `partially_refunded` [2.4]
- [ ] Test connection answers 404 = OK on a real sandbox gateway [4.2]
- [ ] Test buyer/phone accepted; KWD [5.2]

### Tap
- [ ] Charges take major units; amount sent as a JSON string is accepted [3.8]
- [ ] Webhook `hashstring` signature matches our check [3.8]
- [ ] Status mapping: `pending`/processing, ABANDONED/RESTRICTED/TIMEDOUT/UNKNOWN [2.4]
- [ ] `/v2/tokens` body for Apple/Google Pay, a decline answers 200 `DECLINED`, Google Pay gateway name `tappayments` [3.9]
- [ ] `/v2/charges/list` body and answer shape (used to settle unclear wallet charges and by Test connection) [3.9, 4.2]
- [ ] Sandbox keys start `sk_test_` / `pk_test_` [4.2, 6.2]

### Amazon Payment Services (APS)
- [ ] Response codes 006, 071, 777–784 (retryable) and 036 (unknown → expire) behave as mapped; also 06/07/09/10/11/15/17 [2.4, 3.6]
- [ ] CHECK_STATUS by `merchant_reference` works [3.6]
- [ ] CHECK_STATUS for status 14 and 02 returns `merchant_reference`, `authorized_amount`/`captured_amount` (minor units) and `currency`; until confirmed APS payments may be flagged for staff instead of placed [3.12]
- [ ] CHECK_STATUS with the Apple Pay access code/phrase; `apple_*` field names, nested signing, separate Apple Pay access code [3.9, 3.13]
- [ ] Server API host: `sbcheckout`/`checkout.payfort.com` vs `*paymentservices.payfort.com` (fix in `PaymentGatewayType` if wrong) [3.9, 4.2]
- [ ] Test connection on a real sandbox gateway; Test payment hosted-page fields and return [4.2, 5.2]
- [ ] KWD card charge (×1000 minor units) end to end [M3.6]

### Stripe (shoppers, the client's own account)
- [ ] Stripe Dashboard: webhook endpoint `{APP_URL}/api/webhooks/stripe` with `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`; its signing secret (`whsec_`) saved on the client's Stripe provider [10.7]
- [ ] A real test-mode payment through the payment sheet: confirm places the order; the webhook settles one the app never confirmed [10.7]
- [ ] Apple Pay certificate created in the client's Stripe Dashboard for the Apple merchant id; Google Pay in the sheet [10.7, M10.1]
- [ ] KWD/BHD/OMR totals not in whole tens of fils are refused by Stripe (psp_error): decide whether the app should hide Stripe for them [10.7]

### PayPal (shoppers, the client's own PayPal app)
- [ ] PayPal app webhook `{APP_URL}/api/webhooks/paypal` with CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.DENIED; its Webhook ID saved on the client's PayPal provider; Test connection passes (it checks the URL and events) [10.8]
- [ ] Real sandbox webhook: `verify-webhook-signature` answers SUCCESS for our re-encoded event body (PayPal checks the event as we send it back) [10.8]
- [ ] A sandbox payment in the in-app browser: approval returns to the app through `return_scheme`; confirm captures; closing the browser after approving still captures via the webhook [10.8, M10.2]
- [ ] PayPal's currency list in `PaymentGatewayType::supportedCurrencies()` matches PayPal's current docs [10.8]

### Apple Pay / Google Pay
- [ ] Wallet charges in sandbox through Tap (Apple + Google Pay) and APS (Apple Pay) [3.9]
- [ ] Apple Pay merchant id per client: from Tap, or created by us (see open decisions); APS: payment processing certificate via the `.csr` flow in `APPLE_PAY_SETUP.md` [3.9, 5.5]
- [ ] Google Pay production merchant id per client, app set to PRODUCTION [3.9, M3.6]

## 4. Stripe platform billing

- [ ] Production `.env`: live `STRIPE_KEY` and `STRIPE_SECRET`; `STRIPE_CURRENCY`, `STRIPE_CURRENCY_SYMBOL`, `STRIPE_SUBSCRIPTION_INTERVAL` as intended [6.8]
- [ ] Stripe dashboard (live) → Developers → Webhooks: endpoint `{APP_URL}/webhooks/stripe` (no `/api`) with exactly these events: `checkout.session.completed`, `invoice.payment_succeeded`, `invoice.payment_failed`, `customer.subscription.updated`, `customer.subscription.deleted` [6.8]
- [ ] Copy that endpoint's signing secret into `STRIPE_WEBHOOK_SECRET`, then `php artisan config:clear` (webhooks are refused without it) [3.5, 6.8]
- [ ] Check the API version the endpoint is pinned to (both invoice shapes are handled; 2026-02-25.clover moved the subscription to `parent.subscription_details`) [6.8]
- [ ] Stripe → Settings → Customer emails: turn off Stripe's own successful-payment receipts (YottoCode sends its own) [6.8]
- [ ] Manual test-mode run in the browser before switching to live [6.8]:
  - [ ] `.env` `STRIPE_KEY`/`STRIPE_SECRET` = test keys
  - [ ] `stripe listen --forward-to https://<local site>/webhooks/stripe`, put the printed secret in `STRIPE_WEBHOOK_SECRET`, `php artisan config:clear`
  - [ ] Queue worker running (`composer run dev` or `php artisan queue:work`)
  - [ ] `MAIL_MAILER=log` (emails in `storage/logs/laravel.log`) or `MAIL_*` pointed at a mail catcher
  - [ ] Paid: `/subscriptions`, new email, card 4242 4242 4242 4242 → success page + "Start setting up your app"; webhooks answer 200; one welcome + one receipt; reload sends no second welcome; `stripe events resend <evt_id>` → 200 "already handled", no new email
  - [ ] Expired link: close the tab, sign in at `/admin/login` → lands on the current onboarding step; after Finish → dashboard
  - [ ] Declined: 4000 0000 0000 0002 → onboarding shows "We're confirming your payment" + Return to payment; no welcome
  - [ ] Failed renewal: 4000 0000 0000 0341 + test clock / retry invoice → one "Action needed" email, client `past_due`
  - [ ] Cancel in the dashboard → one "subscription has ended" email, client `cancelled`

## 5. Email

- [ ] Production `APP_URL` is the public https portal URL (the email header logo is loaded from it; Gmail won't show it otherwise) [6.9]
- [ ] Production `.env`: `MAIL_MAILER` set to a real mailer (default is `log`) with its credentials (`MAIL_HOST`/`MAIL_PORT`/`MAIL_USERNAME`/`MAIL_PASSWORD`, or `POSTMARK_API_KEY` / `RESEND_API_KEY`) [5.3, 6.8]
- [ ] Production `.env`: `MAIL_FROM_ADDRESS` (default is `hello@example.com`) and `MAIL_FROM_NAME`; sending domain has SPF/DKIM at the DNS host [5.3, 6.8]
- [ ] Production `.env`: `YOTTOCODE_SUPPORT_EMAIL` set and not empty (reply-to and closing line of every status/billing email) [6.2, 6.8]
- [ ] Production `.env`: `CHECKOUT_GUEST_EMAIL` (fallback guest email for clients with no valid contact email) [3.5]
- [ ] Production `.env`: `GUIDES_INVITE_EMAIL`, `GUIDES_SUPPORT_EMAIL`, `GUIDES_SHOPIFY_CHANNEL` (shown in the setup guides) [5.5]
- [ ] A queue worker is running, since all emails are queued (see deploy) [5.3, 6.8]
- [ ] Check in a mail catcher: app status email in en and ar (RTL, English address inside Arabic text) [5.3, 6.2]
- [ ] Check in a mail catcher: welcome, receipt, payment failed, subscription cancelled [6.8]

## 6. Deploy

CI deploys when `release` is pushed (`.github/workflows/deploy.yml`). Ali merges `main` into `release` and pushes.

### Before the deploy
- [ ] Take a full database backup (the 3.18 text conversion and 3.19 image-path conversion can't be undone) [3.18, 3.19, 6.3]
- [ ] On a MySQL copy of production: run `SHOW CREATE TABLE home_layouts` / `templates`, then check that `php artisan migrate` succeeds (covers 2.3's FK/index renames, which were only tested on SQLite) [2.3]
- [ ] Run the two DB checks in section 1 (lowercase-UUID app keys, no shared shop domains) [S1, 3.14]
- [x] `deploy.yml` runs `php artisan queue:restart` (uncommented in d65f653) [3.18, 3.20]
- [ ] Production `.env`: `APP_URL` = the final domain (`https://portal.yottocode.com`); PSP return pages, PSP webhooks and Shopify webhook URLs are built from it [3.5, 3.14]
- [ ] Production `.env`: everything in sections 1, 2, 4 and 5
- [ ] Production `.env`: `CACHE_STORE` and `QUEUE_CONNECTION` (database or redis; locks for `onOneServer()` need a shared cache store) and, for Redis, `REDIS_HOST`/`REDIS_PASSWORD`/`REDIS_DB`/`REDIS_CACHE_DB` [4.3]
- [ ] Production `.env`: `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` stays above the worker `--timeout` (push batches finish under it) [3.20]
- [ ] Production `.env` (only when moving uploads to R2): `PUBLIC_DISK_DRIVER=s3`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION=auto`, `AWS_BUCKET`, `AWS_ENDPOINT`, `AWS_USE_PATH_STYLE_ENDPOINT=true`, and `AWS_URL` = the bucket's public address (without it image addresses point at the private endpoint) [4.3]
- [ ] Before switching to R2: copy `storage/app/public` to the bucket with the same paths, then upload one image in the portal and open its address (R2 has no object ACLs; drop `visibility => public` if the upload fails) [4.3]

### Deploy steps (the order `deploy.yml` runs them)
- [ ] `composer install --no-dev --optimize-autoloader` (adds `google/auth` for Firebase and `league/flysystem-aws-s3-v3` for R2) [3.20, 4.3]
- [ ] `npm ci && npm run build` (portal CSS) [2.3, 3.21, 3.22]
- [ ] `php artisan l5-swagger:generate` [3.18, 3.20, 3.21]
- [ ] `php artisan migrate --force`: theme seeds and renames (2.2, 2.3), drops `home_tabs.layout_data` (3.7), customer push tables `2026_12_08_*` (3.10), clears cached payment settings (3.11), unique payment id per client, renaming duplicates (3.13), `shopper_data_requests` (3.14), `push_token` unique per client (3.15), client languages + text conversion (3.18), image addresses → paths (3.19), deletes OneSignal device rows (3.20), landing pages (3.21), app icon/splash paths (5.1), `payment_test_runs` (5.2), app status (5.3), `payment_gateways.connection_tested_at` (5.4), encrypts `shopify_client_secret` (6.3), design tokens (6.5), `tenants.store_reset_requested_at` (6.6), `stripe_webhook_events` + `subscriptions.activated_at` backfill (6.8), drops the unused USD `packages.price`, adds `addons.sort_order`, drops `stripe_monthly_price_id`/`stripe_yearly_price_id` from `package_pricing` and `addon_pricing` (7.4), adds the missing starter templates (Fashion Classic/Showcase, Grocery Fresh market/Weekly deals; presets staff edited are left as they are), then open the sign-up Template step and check both industries show (8.1) [2.2, 2.3, 3.7, 3.10, 3.11, 3.13, 3.14, 3.15, 3.18, 3.19, 3.20, 3.21, 5.1, 5.2, 5.3, 5.4, 6.3, 6.5, 6.6, 6.8, 7.4, 8.1]
- [ ] Right after `migrate` (by hand, not in `deploy.yml`): first check that production `.env` has `YOTTOCODE_PRICING_COUNTRY=AE` or no `YOTTOCODE_PRICING_COUNTRY` at all (the seeder prices AE only and switches every other country off, so another default country leaves the sign-up page without plans); then `php artisan db:seed --class=PlansSeeder --force`. It creates or updates Starter, Growth and Scale with their AED prices, and the three one-time extras (no add-ons: staff add those in the portal later), and switches off every country except AE and the plan and add-on prices outside it. It **deletes every other plan and add-on with their subscriptions and client add-ons** (prod has test data only; add-on purchases are kept without the add-on). Test clients may be left without a subscription, and their Stripe test-mode subscriptions are not cancelled (Ali: OK). Safe to run again, but a later run also deletes any add-on staff added in the portal since. Then open `/subscriptions` and check it shows the three plans, Growth marked Most popular, in AED [7.4]
- [ ] `php artisan config:clear && php artisan config:cache`, `route:cache`, `view:cache` [3.18, 3.20]
- [ ] `php artisan storage:link` [3.19, 3.21]
- [ ] `php artisan queue:restart` [3.18, 3.20]

### After the deploy
- [ ] Server cron (or Forge scheduler): `* * * * * php artisan schedule:run` (runs `checkout:expire-sessions` every 5 minutes, which also reconciles paid checkouts) [3.6, 4.3]
- [ ] A supervised queue worker (`php artisan queue:work`, Forge daemon) on the production connection: emails, push batches over 200 devices, `SyncClientLanguages`, `RegisterStoreWebhooks`, `ProcessShopperDataRequest`, `CreateShopifyOrderJob`, store reset [3.14, 3.18, 3.20, 5.3, 6.6, 6.8]
- [ ] `php artisan commerce:register-webhooks` (subscribes every connected store to orders/checkouts at the final `APP_URL`) [3.14]
- [ ] Staff: on each client's Client form, check languages and default language (default = the language existing content is written in, normally en) [3.18]
- [ ] Staff: on each client's Client form → Firebase, upload the server key and app files; send a test push [3.20]
- [ ] Staff: check System → Privacy requests opens and staff notifications (bell) arrive [3.6, 3.14]
- [ ] Run the live-Redis test once against the production Redis setup (it is skipped locally and in CI) [4.3]

### Portal browser pass (staff and a client owner, light and dark)
- [ ] `/admin/home-screen`: schedule box, badges, Preview at, preview language switch [3.4, 3.18]
- [ ] Overview in client time (staff and owner) [3.4]
- [ ] `/admin/branding` app icon and splash section; `/admin/store-details` time zone, Shopify section, danger zone (owner/admin/Live) [3.4, 6.1, 6.3, 6.6]
- [ ] `/admin/payment-gateways`: create shows 4 providers, Test connection column and tooltip, edit as admin (secrets locked) and owner, Test payment modal + status page + return page [5.2, 5.4, 6.2, 6.4]
- [ ] `/admin` as owner: "Your app", Needs your action, Submit my app and Submitted; staff attention list + amber badge [5.3, 5.4, 6.2]
- [ ] `/admin/guides`, `/admin/design-system`, `/admin/users` as owner (Team) and staff, onboarding holding page [5.5, 6.4, 6.5, 6.6]
- [ ] Staff: Client form Reset store button (works when Live); saves refused while a reset is pending [6.6]

## 7. Apple and Google store accounts (M3.8)

- [ ] Apple Developer Program + App Store Connect and Google Play Console accounts for the YottoCode demo app; each client's own accounts invite `GUIDES_INVITE_EMAIL` as Admin [M3.8, 5.5]
- [ ] Apple Developer portal: remove the App Groups capability, the old OneSignal app group and the old notification-extension App ID; regenerate provisioning profiles [M6.3]
- [ ] Release builds use `aps-environment` = production (today development) [M3.13]
- [ ] Each client's Firebase project: APNs auth key uploaded (Cloud Messaging → Apple app configuration), so iOS pushes arrive [3.20, M3.13]
- [ ] Apple Pay: merchant id per client in the app entitlement and client config [3.9, M3.6]
- [ ] Android: upload key + `key.properties` per client (release builds stop without it) [M3.3]
- [ ] Real signed build per client: `scripts/build_client.sh clients/<client>.json both --backend=<backend checkout>` exported against production data (not a local DB); check launcher label, URL scheme, Info.plist values, icon background = accent, splash [M3.3, M5.2, M6.1]
- [ ] Crashlytics dSYM upload step runs in release builds [M3.3]
- [ ] On the build Mac: press Ctrl-C during flutter_launcher_icons / native_splash in build_client.sh; the next run restores cleanly [M5.2, M4.2]
- [ ] TestFlight + Play internal track pipeline [M3.8]
- [ ] Infrastructure rename (old domain, demo bundle id, Firebase project, Apple Pay ids) [B4]

## 8. Real-phone test pass (iPhone + Android)

One pass on a physical iPhone and an Android phone (Android 12+; also an older Android for the icon), with a release build of a Fashion client and a Grocery client, against the sandbox payment providers.

### Install, branding, language
- [ ] Launcher icon and splash: client icon with accent background, Android 12 circle crop, older Android adaptive icon, iPhone [M4.2, M6.1]
- [ ] Inter renders on both themes; Fashion selected tabs, chips and prices in the accent colour; buttons in their role colour [M3.3, M6.2]
- [ ] Fresh install on a slow network: splash waits up to ~2.5 s for the client's languages [M3.12]
- [ ] Switch en ↔ ar in Settings: direction, tabs, Home and welcome screens rebuild; Arabic product titles [M2.1, M3.12]
- [ ] Arabic-only client on an English phone opens in Arabic/RTL; installed offline → switches once online or on resume [M3.12]
- [ ] Text falling back to another language uses the screen's direction and looks right (e.g. English text on an Arabic screen) [M3.12]
- [ ] Welcome screens, hero autoplay, announcement bar, rails [M2.2, M3.2]

### Browse
- [ ] Home retry screen when the API is down; "Nothing here yet" for an empty Home [M3.5]
- [ ] PLP filters and price facet; category title → collection; handle deep links [M2.1]
- [ ] Landing page from a section link and from a push: banner + CTA, chips, paging, expired state, both themes, Arabic [M3.14]

### Account
- [ ] Sign up, log in, token renew (leave the app >1 h, resume), log out, delete account (password dialog in Arabic too) [M2.1]
- [ ] Saved address with the country picker; checkout with a saved address; guest wishlist merged after sign-in [M2.1]
- [ ] Country switch (cart cleared, currency follows) [M2.1, M3.10]
- [ ] Sign out in airplane mode, then online + resume: logout goes out and that shopper's push stops; sign out on a slow network is immediate [M3.11]

### Checkout, per provider
- [ ] Tabby, Tamara (en and ar: page loads, return pages close the sheet, order created), Tap card (3DS closes on the https redirect), APS card with the server merchant reference [M2.1, M3.4, M3.9]
- [ ] KWD on APS and Tap [M3.6]
- [ ] Apple Pay (sheet closes before the server charges) and Google Pay, incl. KWD on Google Pay [M3.6]
- [ ] Sign out with a kept wallet session; account switch with a pending payment; new basket after "payment received" [M3.4, M3.6]
- [ ] PSP down (503) → order appears on resume; decline (402) message [M3.4]
- [ ] Bag note in Fashion and Grocery, en and ar [M3.4]
- [ ] After the "basket was not charged" notice the server cart comes back in the bag [M3.6]
- [ ] "Payment received / store is completing your order" and "We're checking your payment" screens in en and ar; "still being confirmed" block [M3.10]
- [ ] Guest → sign in → pay on a merged cart (notice shows); country switch with a kept wallet session [M3.10]
- [ ] Track a shipped order; bag with a real cart [M3.5]

### Push and links
- [ ] Token registers; tap from a closed app opens its screen; tap from background; foreground shows the in-app banner only [M3.13]
- [ ] Signed in → portal "one customer" push arrives; after sign-out or delete it doesn't; after a password change it still arrives [M3.7]
- [ ] Shared "open in app" links open the app on both platforms [M3.3, M3.4]
- [ ] Policy pages and Terms/FAQ/Contact rows open (hidden when not set) [M2.1, M3.4]

### Side by side
- [ ] Screenshots of both themes next to the designs (closes M2.3 item 4) [M2.3, M3.8]

## 9. Open decisions for Ali

### Payments
- [ ] Resuming a suspended client whose billing is past due gives a fresh 7-day grace (shown on the option). Keep, or resume to the original grace end / app stopped? [6.9]
- [ ] Store builds: `play-store-release.yml`, `scripts/distribute.sh` and CI call `flutter build` without `build_client`, so they get no client icon/splash defines or baked theme. Route client store builds through `scripts/build_client.sh`, or mark those as dev-only? [M6.4, M6.1]
- [ ] Tap Apple Pay merchant id: does Tap provide it, or do we create it? [5.5]
- [ ] APS Apple Pay: clients email the provider's `.csr` to support and we send the `.cer` back: right process? [5.5]
- [ ] Also run Test connection with the APS Apple Pay access code + phrase when set? [4.2]
- [ ] APS test-payment return recorded unsigned and the status check decides: OK, or never record APS returns and rely on polling? [6.3]
- [ ] Staff alert volume for abandoned Tabby `created` / Tap `initiated` checkouts (~1 h after expiry): OK? An admin list of flagged sessions? [3.6]
- [ ] Admins can't add a payment provider (owner only): OK? [6.4]
- [ ] Non-public but not secret fields (APS `sha_type`, Tamara notification id, Apple Pay domain) hidden from admins: add a separate secret flag? Mask plain-text secrets and PEM boxes for owners too? [6.4]

### Stripe billing and email
- [x] Failed renewal: Ali chose a 7-day grace (app keeps working 7 days after the first failure) → card 6.9 [6.8]
- [ ] `past_due` / cancelled-after-paying owners keep the portal; block them from onboarding too? [6.8]
- [x] Support address on billing emails and sign-up pages: info@yottocode.com (Ali) [5.3, 6.8]
- [x] PNG logo in emails: yes → card 6.9 [6.8]
- [ ] `GUIDES_INVITE_EMAIL` (default support@; must be a Google account and an Apple Account) and the Shopify sales channel name `GUIDES_SHOPIFY_CHANNEL` (default "YottoCode")? Check the provider dashboard and Firebase/App Store Connect/Play Console menu paths in the guides; screenshots for the dashed boxes [5.5]

### Shopify and clients
- [ ] Client admins may reconnect Shopify too (today owner and staff only)? [6.3]
- [ ] After reconnecting to a different store: sync categories automatically, or show a "sync now" notice? [6.3]
- [ ] Auto-delete privacy request exports after 90 days? [3.14]
- [ ] Store name = client name, or a separate Store name field the app also gets? [6.2]
- [ ] Keep the privacy policy link in the Setup list's Store details step? Full needs-action reason on the badge or 80 characters? [6.2]
- [ ] Should "Home screen published" require publishing in the editor (not a tab auto-created by Sync categories)? [5.4]
- [ ] Failed checkouts on the staff attention list from 3+ (default) or from 1? [3.3]
- [ ] Staff keep "Users" while clients see "Team": OK? [6.4]
- [ ] Set `TRACKING_OVERRIDE_SECRET` anywhere (e.g. staging)? [S1]

### App look and builds
- [ ] Grocery heading/price/button weights 800 or 700? [M3.1, 6.5]
- [x] Button and price weights: per client from its theme, baked in at build time (Ali) → cards 6.9 item 3 and M6.4 [M6.2]
- [ ] Grocery selected tab = primary (chips) or text_primary (bottom nav)? Section gap as a step name rather than px? New themes default to Fashion values? [6.5]
- [ ] Design system: allow a "none" section gap, or keep the minimum? [6.5]
- [ ] Clients set the splash colour too, or staff only? [6.1]
- [ ] Client config icon/splash: refuse instead of ignore with a warning? `--demo` flag OK as the demo-build marker? White icon background for a client with no theme? [6.1, M6.1]
- [ ] Separate dark-mode splash needed? [M4.2]
- [ ] Mobile CI: remove `continue-on-error: true` from the test job and step so failing tests turn CI red? Release workflow on Flutter 3.50.1 OK? [M5.1, M4.1]

### Infrastructure
- [ ] Which Redis in production (on the Forge app server, or a managed one shared by all servers/workers)? Switch `CACHE_STORE`/`QUEUE_CONNECTION` to redis at launch or later? [4.3]
- [ ] Which R2 account/bucket, and its public address for `AWS_URL` (custom domain or r2.dev)? Copy existing uploads by an artisan command or rclone? [4.3]

### Code housekeeping
- [ ] Add `opis/json-schema` as a dev dependency (contract tests use a small in-test validator)? [2.2]
- [ ] Grocery clients: merge extra category grids into one, or is logging enough? [2.2]
- [ ] `composer test` exceeds Composer's 300 s timeout: raise `process-timeout` in composer.json, or use `php artisan test`? [6.3]
