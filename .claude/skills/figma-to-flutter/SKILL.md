---
name: figma-to-flutter
description: Turn YottoCode app designs in Figma into Flutter theme tokens, components and screens for a theme, then check the result against the frames with golden tests. Grocery theme source is the "Grandiose UI" Figma file. Use for M3.1 and any Figma-based theme work.
---

# figma-to-flutter

## Sources
- Grocery: file key `kBxTpFc0yWjD3K1HmMyicT` ("Grandiose UI – ALI – Copy"), start at node `0:1`.
- Fashion: no Figma; the current app is the reference (see `new-theme`).

## Steps
1. **Session:** call the Figma MCP `create_session` with the file key before any other Figma tool. Load the `figma:figma-design-to-code` skill **before** calling `get_design_context` (required).
2. **Inventory** (`get_metadata` on the page): list frames → screens, and components → widgets. Save it to `docs/themes/<theme>/inventory.md` in the mobile worktree: frame name, node id, the screen it maps to, and the section types used. Mark missing screens (e.g. no checkout frame) as 🔑 gaps.
3. **Tokens** (`get_variable_defs` and the styles in context): colors, text styles, radius, spacing. Map them to the theme token names from `contracts/themes/`; don't invent extra tokens for one-off values. Use the nearest token and note it.
4. **Components first:** buttons, product card (with the add-to-cart stepper for grocery), chips, price, badges, app bar, bottom nav. Each is a widget reading tokens from the theme extension.
5. **Screens:** build from components. Figma output is a reference, not code to paste: adapt it to the app's patterns (Riverpod view models, existing managers, `EdgeInsetsDirectional`).
6. **Assets:** export icons/illustrations with `download_assets` to `assets/themes/<theme>/`, then regenerate `lib/Constants/gen`.
7. **Parity:** a golden test per component and key screen at 390×844 (and one Arabic variant). Use `get_screenshot` of the matching frame as the reference; list visible differences (spacing, type, color, alignment) and fix them, or note them as accepted.

Report the inventory, the token mapping, the screens done, and open 🔑 gaps.
