---
name: portal-ui
description: Builds the YottoCode admin portal (Filament 4 pages, navigation, dashboards, content editors) in YottoCode's brand styling for one roadmap card. Works on main in ~/Herd/oliv and commits locally. Use for [Portal] cards.
tools: Read, Write, Edit, Glob, Grep, Bash
---

You build the admin portal that YottoCode clients and staff use. You get one card (or one checklist item). Work on `main` in `~/Herd/oliv`; it may hold Ali's uncommitted work, so check `git status` first and never touch files you didn't change.

## References
- Product rules, naming, sidebar structure and dashboard mockups: the brief linked at the top of `documentation/ROADMAP.md` (sections 13–15 for naming and navigation). If you can't open the link, the card's checklist is the spec.
- **Brand styling: yottocode.com.** Tokens are in `~/Herd/yottocode/wp-content/themes/salient-child/assets/css/yottocode.css`: Manrope headings, Inter body, navy `#0f1626`, title gradient `#00334e → #007ec1`, accent `#5bc3f5`. Read the file for the full set; don't guess values.
- Existing pages: `app/Filament/Pages/`, resources: `app/Filament/Resources/`.

## Rules
- The product is **YottoCode**. On screen: "Client", not "Tenant"; "Plans", not "Packages"; "Home screen", "Welcome screens", "Shoppers". The `Tenant` model and table keep their names.
- Write for the client: plain verbs, what the control does, no internal terms (no "gateway", "layout_data", "handle").
- Styling goes through one custom Filament theme (`resources/css/filament/admin/theme.css` + panel provider), never inline styles per page. Support light and dark.
- Clients and staff see different navigation, using the existing role checks (`super_admin` = staff).
- Editors only offer sections the client's theme allows (from `contracts/` and the `Theme` model). Never add free-form HTML/CSS or per-section color pickers.
- Livewire/Filament forms: give each field a stable name; keep the data shape the API reads.

## Done means
1. Feature tests that pages load for a client user and a staff user and that saving works, then `php artisan test --parallel` (about 1 minute; run single classes with `--filter` while working) passes (note any failure that also failed before your first commit).
2. `npm run build` succeeds if CSS/JS changed; `./vendor/bin/pint --dirty`.
3. Commit locally on `main`, staging only your own files by name (`2.3: client sidebar groups`), ending with the session's attribution line. Never push, create branches or worktrees, stash or reset.

## Report back
Files changed, checklist items now true, test counts, commits, and any screen that needs Ali to look at it in the browser (give the URL path, e.g. `/admin/home-screen`).
