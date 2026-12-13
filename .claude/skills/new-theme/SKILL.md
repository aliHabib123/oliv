---
name: new-theme
description: Create a YottoCode app theme (industry template such as fashion or grocery) across backend and mobile: tokens, allowed sections and default order, image ratios, seeds, fixtures, Flutter ThemeData and section widgets, and every app screen restyled. Use for theme cards (M2.3 Fashion, M3.1 Grocery) and future industry themes.
---

# new-theme

A theme is design tokens + which sections a client may use + their default order + image ratios + the app's look on every screen. Clients pick one at onboarding; they can't edit layout beyond show/hide/reorder.

## Inputs
- Theme key (`fashion`, `grocery`, …) and the design source: a Figma file (use the `figma-to-flutter` skill), or screenshots of the current app (Fashion has no Figma; the current app is its reference).

## Steps
1. **Inventory:** list every screen and component in the source, and map each home block to an existing section type. Blocks with no matching type become new types via the `section-type` skill, or a 🔑 question if they change scope (e.g. grocery delivery slots).
2. **Tokens** (`contract-keeper` + `backend-dev`): colors (primary, surface, text, accent, sale, success/warning/error), type scale + font families, radius, spacing, elevation, image ratios per slot. Validate against `contracts/themes/v<N>/theme.schema.json`; add `contracts/fixtures/home-v2/<theme>-default.json`; seed the `Theme` row with allowed sections + default order.
3. **App theme** (`flutter-dev`): `lib/Themes/<theme>/<theme>_theme.dart` producing `ThemeData` + a `ThemeExtension` with the tokens; fonts declared in `pubspec.yaml`; theme chosen at runtime from the API.
4. **Sections:** a widget per allowed section type in `lib/Themes/<theme>/sections/`, registered for this theme.
5. **Screens:** restyle every screen from tokens only (home, listing, product, search, cart, checkout, account, orders, wishlist, welcome screens). Shared screen logic stays shared; only presentation differs per theme.
6. **Check:** golden tests per section and per key screen in `en` and `ar`; compare with the source (Figma frames or the captured screenshots) and list differences.
7. **QA** with `qa-reviewer`.
