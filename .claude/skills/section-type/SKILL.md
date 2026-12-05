---
name: section-type
description: Add or change a home-screen section type end to end across YottoCode's backend, portal and mobile app (schema + fixtures, API resource, portal editor fields, Flutter widget per theme, tests on both sides). Use when a card adds a section (e.g. announcement bar, banner pair, deals rail) or changes a section's fields.
---

# section-type

Order matters: the contract first, then the backend, portal and app. One local commit per step, on `main` in each repo.

1. **Contract** (`contract-keeper`): `contracts/sections/v<N>/<type>.schema.json` with `id`, `type`, `visible`, `props`, optional `schedule`; shopper-facing text as `{en, ar}`; images with the theme ratio name. Add the section to the fixtures (`contracts/fixtures/home-v2/*.json`) for each theme that allows it. Add a CHANGELOG line, then sync to mobile.
2. **Themes:** add the type to `allowed_sections` (with a cap if repeatable) of the themes that should offer it, in the theme seeds.
3. **Backend** (`backend-dev`): resolve the section in the `/v1/home` v2 resource (links resolved through the commerce layer, schedule applied, images absolute). Extend the contract test so the seeded output equals the fixture.
4. **Portal** (`portal-ui`): an editor block with only the client-facing fields: the shared link picker for links, the image upload cropped to the theme ratio, and AR/EN text inputs. Plain-language labels. Show the section only if the client's theme allows it.
5. **Mobile** (`flutter-dev`): a Dart model parsed from the fixture; one widget per theme (`lib/Themes/<theme>/sections/<type>.dart`) registered in the section registry; RTL-safe; a widget test that renders every fixture containing the type, in `en` and `ar`.
6. **QA** (`qa-reviewer`) on the card's commits in both repos.

Checklist when finished: schema + fixtures + changelog · theme seeds · API resource + contract test · portal block + test · Flutter model + widget per theme + tests · both test suites green.
