---
name: daily-update
description: Write today's YottoCode daily update (Done / In progress / Next / Blocked) from the roadmap status file and today's commits on main in both repos, saved to documentation/daily-updates/YYYY-MM-DD.md. Use when asked for the daily update or status, and at the end of every next-card cycle.
---

# daily-update

1. Read `documentation/ROADMAP_STATUS.md` (statuses, notes, log) and the checklists in `documentation/ROADMAP.md`.
2. List today's commits on `main` in each repo (each message starts with its card id):
   `git -C <repo> log main --since="today 00:00" --format="%h %s" --no-merges`
   (repos: `~/Herd/oliv`, `~/projects/yottocode-app`).
3. Write `documentation/daily-updates/<YYYY-MM-DD>.md`, replacing any earlier version from today:

```
YottoCode — daily update · <date>
Week <n> of 3 · Portal & API: <x>/<y> cards · Mobile: <x>/<y> cards

Done:        <card> <title> (on main)
In progress: <card> <title> (<ticked>/<total> items) · today: <one line from commits>
Next:        <card> <title>
Blocked 🔑:  <card> <exact question for Ali>
```

Rules: "Done" means status `merged`. Count items only from real `[x]` ticks. One line per card, plain words, no commit hashes in the summary lines. Week number from the Timeline table in ROADMAP.md (week 1 = 16–22 Nov 2026). If nothing changed today, say so in one line.

4. Print the update in the reply too. Don't post it anywhere else (Ali chose local-only).
