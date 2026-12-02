# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project status

No application code exists yet. This repo currently contains only the 10xDevs AI toolkit scaffolding (`.claude/skills/`) and planning artifacts under `context/foundation/`. There is no `composer.json`, `package.json`, build step, linter, or test runner to invoke — don't invent commands for these. Run `/10x-bootstrapper` to scaffold the application per `context/foundation/tech-stack.md` before expecting any of that tooling to exist.

## What this project is

Kowalski Skycar Vouchering: a web app for a single car service workshop to track employee working hours and calculate payroll. Two roles:

- **Admin** — creates employee accounts, sets/updates each employee's hourly rate, views daily work logs (per employee), total hours per day, and calculated daily/weekly/monthly earnings for all employees.
- **User (employee)** — logs in, clicks Start/Stop to track work time, has read-only access to their own daily hours, their own hourly rate, and their own calculated earnings for the current day/week/month. Can never see another employee's data.

Core business rule: earnings are derived by multiplying hours worked (computed from an employee's Start/Stop timestamp pairs) by that employee's currently assigned hourly rate, aggregated into daily, weekly, and monthly totals.

Full detail lives in `context/foundation/prd.md` (functional requirements, success criteria, non-goals) — read it before planning a change.

## Locked tech stack — non-negotiable

`context/foundation/tech-stack.md` records this as an explicit, deliberate choice (not a framework-default recommendation — the registry's vetted default for PHP was Laravel and was knowingly rejected):

- **Backend**: plain PHP 8, REST JSON endpoints, raw PDO with prepared statements (no ORM), native `$_SESSION`-based sessions (no framework auth layer). No Composer, no framework.
- **Frontend**: pure vanilla HTML5, CSS3, ES6 JavaScript using `fetch()`. No frameworks, no build tools (no bundler, no transpiler, no npm build step).
- **Database**: MySQL 8.0, `utf8mb4` encoding.
- **Hosting**: home.pl shared hosting (FTP/cPanel deploy; MySQL on host:port `mysql8:3380`).
- **CI/CD**: GitHub Actions, auto-deploy on merge to `main`.

This stack intentionally fails 2 of 4 agent-friendly quality gates (no framework-enforced folder/routing conventions, untyped JS) — a known, accepted trade-off. Since nothing enforces structure automatically, be deliberate and consistent about file layout, naming, and request/response shape across endpoints — there's no framework to fall back on for that discipline.

## Known open decisions

From `context/foundation/prd.md` § Open Questions:

1. ~~Does an hourly-rate change apply retroactively or only going forward?~~ Resolved by `auth-and-users`: forward-only, via an insert-only `employee_rates` history table — see `context/foundation/prd.md` § Open Questions.
2. Should double clock-in (overlapping Start sessions across tabs/devices) be explicitly prevented? — not yet resolved, don't resolve silently in an implementation.

## Where to look

- `context/foundation/prd.md` — product requirements: FRs, user stories, access control, non-goals.
- `context/foundation/tech-stack.md` — stack decision and rationale.
- `context/foundation/shape-notes.md` — discovery notes and the Socratic reasoning behind FR decisions.
- `context/changes/` — in-flight change folders (one per unit of work, created via `/10x-new`); empty until work starts.
- `context/archive/` — completed changes, moved here via `/10x-archive`.

<!-- BEGIN @przeprogramowani/10x-cli -->

## 10xDevs AI Toolkit - Module 5, Lesson 5 (Async & Remote Agents)

Delegate a bounded, planned change and come back to review it. Control doesn't disappear; it moves to the task contract, the sandbox setup and the review at the end.

```
/10x-plan -> /goal + /10x-goal-implement (interactive or claude -p) -> review the commits and the manual checklist
```

### Task Router - Where to start

| Skill | Use it when |
| --- | --- |
| `/10x-goal-implement <change-id>` | An approved `context/changes/<id>/plan.md` should run unattended. Pair it with `/goal <condition>`; it commits each phase on green and ends with pending manual checks. |
| `/10x-implement` | You want to steer each phase yourself. |

### Hard rules

- **Delegate only planned work.** No approved `plan.md`, no unattended run.
- **Bound every run.** The `/goal` condition names the finish state and a turn limit.
- **A green run is not a finished change.** Review the commits and work through the manual checklist before merging.
- **Give the sandbox only the secrets and network access the task needs.**
- **Watch parallel and remote runs from one place.** Run each unattended session in its own herdr workspace so you can see which agents are working, blocked or done and step in from the browser (setup in the M2L6 Deep Dive).

<!-- END @przeprogramowani/10x-cli -->
