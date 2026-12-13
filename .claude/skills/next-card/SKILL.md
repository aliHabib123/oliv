---
name: next-card
description: Run one unattended work cycle on the YottoCode roadmap across both repos (backend/portal ~/Herd/oliv and mobile ~/projects/yottocode-app). Picks the next card on each track, dispatches the right agent to work on main, gets it QA-reviewed, and updates ROADMAP.md, ROADMAP_STATUS.md and today's daily update. Local commits only. Use as the target of `/loop /next-card`, or when asked to "continue the roadmap".
---

# next-card: one work cycle

Ali has authorized unattended work **committed locally on `main`** in both repos. There are no card branches or worktrees. Nothing leaves this machine: no `git push`, no PRs, no store or production changes. When something needs Ali, record it and move on to other work. Never stop and wait.

## Paths
- Backend repo: `~/Herd/oliv`, on `main`.
- Mobile repo: `~/projects/yottocode-app`, on `main`.
- Either checkout may hold Ali's uncommitted work. Run `git status` before starting; never stage, commit, stash, reset or overwrite files you didn't change. Stage files by name, never `git add -A`.

## 1. Read state
Read `documentation/ROADMAP.md` (cards and `- [ ]` checklists) and `documentation/ROADMAP_STATUS.md`. Check both repos are on `main` (`git -C <repo> branch --show-current`); if one isn't, record it as `blocked 🔑` for Ali instead of switching branches.

## 2. Pick at most one card per track
Tracks: **Portal & API** (`[API]`, `[Portal]` cards) and **Mobile** (`[Mobile]`). On each track, take the first card in roadmap order that is `todo` or `in-progress`, isn't `blocked 🔑`, and whose "Needs" in the status file are `merged`. Exception: on the API track, **2.2 goes before 2.1**, because the mobile track waits on it.

If neither track has a card, go to step 6. If every card is `merged` or `blocked 🔑`, write the daily update and end the loop (ScheduleWakeup with `stop: true`).

## 3. Start the card
Note the starting commit of each repo the card touches (`git -C <repo> rev-parse HEAD`) in `documentation/card-notes/<card>.md`, so QA can review the card's commits as one range. Every commit message starts with the card id (`2.1: …`), so the card's commits can also be listed with `git log --grep='^<card>:'`. Mobile: `flutter pub get`. Tests use in-memory SQLite; never run `migrate` or seeders against Ali's local MySQL.

Record the repo and `in-progress` in the status file.

## 4. Dispatch (both tracks in parallel, in one message)
Agent by tag: `[API]` → `backend-dev`, `[Portal]` → `portal-ui`, `[Mobile]` → `flutter-dev`.
Cards that define or consume data shapes (**2.2, 3.2, M2.2, M3.2**) start with `contract-keeper` (define on the backend, then sync to mobile) before the dev agent.

Brief each agent with: card ID and title; the **next one or two unchecked checklist items** (not the whole card); the repo path (work on `main`); finished cards it builds on; and "commit locally on main, only your own files, never push". Keep each cycle to work an agent can finish and test in one go.

## 5. Gate and record
- When a card's last checklist item is reported done, run `qa-reviewer` on the card's commits (starting commit..HEAD). On FAIL, send the findings to the same dev agent once, then re-review. Still FAIL → `blocked 🔑` with the findings summarized in Notes.
- PASS → status `merged` (it is already on `main`).
- Tick `- [x]` in ROADMAP.md only for items the agent reported done with a commit. Ticks on the final item wait for QA PASS.
- Anything an agent reports as needing Ali (a decision, store account, Figma gap, missing toolchain) → `blocked 🔑` + the exact question in Notes. Then continue with the other track.
- Append one line per card to the Log in ROADMAP_STATUS.md: `YYYY-MM-DD HH:MM · <card> · <what changed> · <commit>`.
- Keep the card's Notes cell short (current state, open 🔑 questions, pre-deploy checks): rewrite it, don't append. Put the details (commits, QA findings, defaults taken) in `documentation/card-notes/<card>.md`, newest at the bottom.

## 6. Daily update
Run the `daily-update` skill (it overwrites today's file, so running it every cycle is fine).

Then commit the cycle's roadmap files on `main` (`ROADMAP.md`, `ROADMAP_STATUS.md`, `card-notes/`, `daily-updates/`, staged by name) as `docs: next-card cycle <date> <time>`.

## 7. Pace
In a `/loop`, schedule the next cycle soon (60–120 s) while cards are moving. If both tracks are blocked, schedule 1800 s so a fix from Ali gets picked up.

## Never
`git push` · open PRs · create branches or worktrees · touch `release` · `git reset --hard`, `git stash` or `git checkout --` on files you didn't change · commit Ali's uncommitted work · change signing, bundle ids, Firebase, store, DNS or production config · install system software.
