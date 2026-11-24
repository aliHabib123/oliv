# Roadmap status

Owned by the `next-card` skill. One row per card. Checklist ticks live in `ROADMAP.md`.

Statuses: `todo` · `in-progress` · `review` (branch ready for Ali) · `blocked 🔑` · `merged` (Ali merged it)

Branches are **local only**. Nothing is pushed. Worktrees live in `~/projects/yottocode-worktrees/<repo>/<card>`.

| Card | Track | Status | Branch | Repo | Notes |
|---|---|---|---|---|---|
| 2.1 | API | todo | | oliv | |
| 2.2 | API | todo | | oliv | Hand-off to M2.2: do first in week 2 |
| 2.3 | Portal | todo | | oliv | |
| M2.1 | Mobile | todo | | yottocode-app | Needs M1 (builds green, no hard-coded stores) |
| M2.2 | Mobile | todo | | yottocode-app | Needs 2.2 |
| M2.3 | Mobile | todo | | yottocode-app | Needs M2.2 |
| 3.1 | Portal | todo | | oliv | Needs 2.2, 2.3 |
| 3.2 | Portal | todo | | oliv | Needs 2.2 |
| 3.3 | Portal | todo | | oliv | Needs 2.3 |
| M3.1 | Mobile | todo | | yottocode-app | Needs M2.2 |
| M3.2 | Mobile | todo | | yottocode-app | Needs M2.2, 3.2 |
| M3.3 | Mobile | todo | | yottocode-app | Needs store accounts 🔑 |

## Mobile baseline (24 Nov 2026, Flutter 3.50.1, branch `ms-branch-new`)

- `flutter analyze`: **1 error**: `tokenizeCard` isn't defined on `TapPaymentService` (`lib/Screens/NonBottomBar/Checkout/Add Card Screen/ViewModel/add_card_view_model.dart:80`), which breaks the build. Also 28 warnings and 453 infos; most infos are the Flutter 3.47+ `material.dart` deprecation.
- `flutter test`: 181 passed, 6 failed.
- `flutter pub get` on this SDK rewrites `pubspec.lock`, `analysis_options.yaml` and `macos/.../GeneratedPluginRegistrant.swift`. Expect those in the first mobile commit.
- M1 is marked done, but none of this is fixed yet. The first mobile card fixes the analyzer error and the 6 failing tests before anything else.

## Log
<!-- next-card appends one line per run: date · card · what changed · commit -->
