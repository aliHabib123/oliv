# What we need to build and publish a client's app

Written 20 Dec 2026 for card 10.10. It covers which Setup steps the **build** needs, which only the **store review** needs, and which only make the app work fully for shoppers. Staff choose on **Setup rules** which of the last six steps a client must finish before "Submit my app".

The build is `scripts/build_client.sh clients/<client>.json` in the app repo. It reads its files from the portal export `php artisan client:app-assets <app_key> <folder>` (icon, splash, theme, analytics, sign-in) and `php artisan client:firebase-files`.

## The short answer

| # | Setup step | Build needs it? | Store review needs it? | What happens if it is skipped |
|---|---|---|---|---|
| 1 | Connect your store (Shopify) | **Yes** | Yes | The app has no products. Always required. |
| 2 | Industry and template | **Yes**: the build bakes in the theme (`theme.json`) and stops without one | — | Always required. |
| 3 | Branding (name, logo, colours, icon, splash) | **Yes**: the build stops without a valid icon and splash | Yes (app name and icon) | Always required. |
| 4 | Top-level categories | No (read at runtime) | Yes in practice | Shoppers can't browse. Always required. |
| 5 | Store details (email, phone, privacy policy) | No | **Yes**: Apple and Google require a privacy policy link | Always required. |
| 6 | Payments | No | Likely: reviewers place a test order | Checkout fails until a provider is added. **Fine to make optional for testing.** |
| 7 | Firebase | No: the build falls back to YottoCode's own Firebase files | No | No push notifications or analytics for this client. Needed before a real release. |
| 8 | App store accounts (invite YottoCode) | No to build | **Yes to publish** under the client's name | We can only send test builds through YottoCode's own accounts. |
| 9 | Analytics | No: it is on when Firebase is | No | No Google Analytics for the client. Safe to make optional. |
| 10 | Google and Apple sign-in | No: without it, the build has only the store's own sign-in or guest checkout | Apple requires Sign in with Apple when Google sign-in is offered (our step handles this) | Shoppers can't sign in with Google or Apple. Safe to make optional. |
| 11 | Publish your Home screen | No (read at runtime) | Yes in practice: an empty first screen is rejected | The app opens on an empty Home screen. |

Steps 1–5 always stay required: the portal itself waits for them, and the build needs 1–3.

## To test the submit flow now (no payment provider)

On **Setup rules**, set **Payments** to Optional. If you don't want to wait for Firebase or the store invites either, also set **Firebase**, **App store accounts** and **Analytics** to Optional.

The client finishes steps 1–5, plus Sign-in and the Home screen if those stay required, then presses "Submit my app".

Set these steps back to Required before real clients go live.

## What the build itself takes, file by file

- **App key, app name, API address, app scheme**: from `clients/<client>.json`. Required.
- **Icon and splash** (`icon.png`, `splash.png`, `app-assets.json`): from Branding. The build stops without them.
- **Theme** (`theme.json`): from the template and Branding. The build stops without it.
- **Analytics** (`analytics.json`): from the Analytics step. Optional; missing means off.
- **Sign-in** (`sign-in.json`): from the Sign-in step. Optional; it adds the callback schemes and the Sign in with Apple entitlement.
- **Firebase files** (`google-services.json`, `GoogleService-Info.plist`): from the Firebase step, saved by staff. Optional; without them the build uses the repo's own files.
- **Bundle ids**: today the repo's own (`android/app/build.gradle`, the Xcode project). A per-client bundle id comes with B27 (build from the portal). The client's Firebase files must match it.
- **Signing**: Android uses `android/key.properties`. iOS builds unsigned now; signing in the client's account needs the App store accounts step (B27/B29).

## Not part of Setup

**Store listing** (card 10.9) is optional and never blocks. YottoCode fills in anything the client leaves empty.
