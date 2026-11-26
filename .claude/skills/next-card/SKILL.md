---
name: next-card
description: Run one unattended work cycle on the YottoCode roadmap across both repos (backend/portal ~/Herd/oliv and mobile ~/projects/yottocode-app). Picks the next card on each track, sets up a local worktree branch, dispatches the right agent, gets it QA-reviewed, and updates ROADMAP.md, ROADMAP_STATUS.md and today's daily update. Local commits only. Use as the target of `/loop /next-card`, or when asked to "continue the roadmap".
---

# next-card: one work cycle

Ali has authorized unattended work **on local branches only**. Nothing leaves this machine: no `git push`, no PRs, no merges into `main`/`release`, no store or production changes. When something needs Ali, record it and move on to other work. Never stop and wait.

## Paths
- Backend repo (Ali's checkout, which has uncommitted work of his): `~/Herd/oliv`. **Only touch these files in it:** `documentation/ROADMAP.md`, `documentation/ROADMAP_STATUS.md`, `documentation/card-notes/`, `documentation/daily-updates/`. All code work happens in worktrees.
- Mobile repo: `~/projects/yottocode-app`
- Worktrees: `~/projects/yottocode-worktrees/<oliv|yottocode-app>/<card-id>`

## 1. Read state
Read `documentation/ROADMAP.md` (cards and `- [ ]` checklists) and `documentation/ROADMAP_STATUS.md`. Refresh merge status: for every card in `review`, if `git -C <repo> branch --merged main` lists its branch, set it to `merged` and remove its worktree (`git worktree remove`, only if clean).

## 2. Pick at most one card per track
Tracks: **Portal & API** (`[API]`, `[Portal]` cards) and **Mobile** (`[Mobile]`). On each track, take the first card in roadmap order that is `todo` or `in-progress`, isn't `blocked 🔑`, and whose "Needs" in the status file are `review` or `merged`. Exception: on the API track, **2.2 goes before 2.1**, because the mobile track waits on it.

If neither track has a card, go to step 6. If every card is `review`, `merged` or `blocked 🔑`, write the daily update and end the loop (ScheduleWakeup with `stop: true`).

## 3. Worktree
If the card has no branch yet:
- Branch name: `card/<id>-<short-slug>` (e.g. `card/2.2-section-schema`).
- Base: the branch of an unmerged card it depends on in the same repo; otherwise the repo's `release/sprint-2` if it exists and isn't merged into `main` yet (it holds every Week 2 card); otherwise `main` for the backend. For mobile, use `main` if `git merge-base --is-ancestor ms-branch-new main` succeeds, else `ms-branch-new`, and note that in the status Notes.
- If it depends on two unmerged branches in the same repo, create from one and `git merge --no-edit` the other into the **card branch** (never into `main`).
- `git -C <repo> worktree add <worktree-path> -b <branch> <base>`
- Backend worktree: `composer install -q --no-interaction`, `cp ~/Herd/oliv/.env .env` if missing, then give it its own database so nothing touches Ali's local MySQL: set `DB_CONNECTION=sqlite` and `DB_DATABASE=<worktree-path>/database/card.sqlite` in that `.env`, `touch database/card.sqlite`, `php artisan migrate -q`. Never run `migrate` or seeders against Ali's database. Mobile: `flutter pub get`.

Record the branch, repo and `in-progress` in the status file.

## 4. Dispatch (both tracks in parallel, in one message)
Agent by tag: `[API]` → `backend-dev`, `[Portal]` → `portal-ui`, `[Mobile]` → `flutter-dev`.
Cards that define or consume data shapes (**2.2, 3.2, M2.2, M3.2**) start with `contract-keeper` (define on the backend, then sync to mobile) before the dev agent.

Brief each agent with: card ID and title; the **next one or two unchecked checklist items** (not the whole card); the worktree path and base branch; finished cards it builds on; and "commit locally, never push". Keep each cycle to work an agent can finish and test in one go.

## 5. Gate and record
- When a card's last checklist item is reported done, run `qa-reviewer` on the branch. On FAIL, send the findings to the same dev agent once, then re-review. Still FAIL → `blocked 🔑` with the findings summarized in Notes.
- PASS → status `review` (ready for Ali to merge).
- Tick `- [x]` in ROADMAP.md only for items the agent reported done with a commit. Ticks on the final item wait for QA PASS.
- Anything an agent reports as needing Ali (a decision, store account, Figma gap, missing toolchain) → `blocked 🔑` + the exact question in Notes. Then continue with the other track.
- Append one line per card to the Log in ROADMAP_STATUS.md: `YYYY-MM-DD HH:MM · <card> · <what changed> · <commit>`.
- Keep the card's Notes cell short (current state, open 🔑 questions, pre-deploy checks): rewrite it, don't append. Put the details (commits, QA findings, defaults taken) in `documentation/card-notes/<card>.md`, newest at the bottom.

## 6. Daily update
Run the `daily-update` skill (it overwrites today's file, so running it every cycle is fine).

## 7. Pace
In a `/loop`, schedule the next cycle soon (60–120 s) while cards are moving. If both tracks are blocked, schedule 1800 s so a fix from Ali gets picked up.

## Never
`git push` · open PRs · merge into `main`/`release` · `git reset --hard` or `branch -D` on branches with unmerged commits · edit code in `~/Herd/oliv` itself · change signing, bundle ids, Firebase, store, DNS or production config · install system software.
