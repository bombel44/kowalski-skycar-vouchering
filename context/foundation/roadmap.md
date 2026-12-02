---
project: Kowalski Skycar Vouchering
version: 1
status: draft
created: 2026-12-02
updated: 2026-12-02
prd_version: 1
main_goal: quality
top_blocker: decisions
milestone_id: time-tracking-and-payroll
milestone_seq: 1
milestone_status: done
---

# Roadmap: Kowalski Skycar Vouchering

> Derived from `context/foundation/prd.md` (v1) + auto-researched codebase baseline.
> Edit-in-place; the next milestone continues this file. Archive only when an independent roadmap replaces it.
> Slices below are listed in dependency order. The "At a glance" table is the index.

## Milestone

**M-1: Time tracking and payroll calculation** — Status: done

- **Intent:** Deliver the core time-tracking and earnings-calculation loop — employee Start/Stop sessions, computed hours/earnings for the employee, and the admin's cross-employee payroll review — on top of the identity/roles foundation already shipped.
- **Source materials:** `context/foundation/prd.md` (v1)
- **Done when:** every F-NN and S-NN below is `done`.
- **Scope anchors:** FR-003, FR-004, FR-005, FR-007, FR-008, FR-009, FR-011, US-01, US-02

## Vision recap

A car service workshop has no existing process for tracking employee hours or calculating payroll. The insight is that a purpose-built, two-role app (admin / employee) is simpler and cheaper to run for a single small workshop than a generic time-tracking SaaS — it does exactly the two jobs needed: clocking time and calculating earnings.

## North star

**S-01: Employee tracks a work session and sees today's hours/earnings** — the smallest end-to-end flow that proves the core product hypothesis: that the Start/Stop → hours → earnings computation loop is correct. Everything else in this milestone only matters if this works, since the admin's payroll review (S-03) has nothing real to show until session data exists.

> "North star" here means: the smallest end-to-end slice whose successful delivery would prove the core product hypothesis — placed as early as its prerequisites allow, because everything else only matters if this works.

## At a glance

| ID   | Change ID                    | Outcome (user can …)                                                              | Prerequisites | PRD refs                          | Status   |
| ---- | ----------------------------- | ----------------------------------------------------------------------------------- | -------------- | ---------------------------------- | -------- |
| F-01 | auth-and-users                | (foundation) admin/employee identity, roles, and forward-only rate history exist and are enforced | —              | FR-001, FR-002, FR-006, FR-010, FR-012 | done     |
| S-01 | work-session-tracking         | Employee clicks Start/Stop and immediately sees today's computed hours and earnings | F-01           | US-01, FR-007, FR-008, FR-009, FR-011 | done |
| S-02 | employee-week-month-totals    | Employee sees their own hours and earnings totals for the current week and month    | S-01           | FR-009, FR-011                     | done |
| S-03 | admin-payroll-review          | Admin sees, for every employee, the daily work log, daily hour totals, and day/week/month earnings | S-01, S-02     | US-02, FR-003, FR-004, FR-005      | done |

## Baseline

What's already in place in the codebase as of `2026-12-02` (auto-researched + user-confirmed).
Foundations below assume these are present and do NOT re-scaffold them.

- **Frontend:** present — vanilla HTML/JS, 3 role-scoped pages (login, admin, employee), client-side redirects via `window.location.href` (`public/js/app.js:2,10`); no router library, matching the locked no-build-tools stack.
- **Backend / API:** present — plain PHP, 5 endpoints under `public/api/*.php`, shared `json_response()`/`json_input()` helpers (`src/http.php:5-27`).
- **Data:** partial — PDO/MySQL singleton (`src/db.php:6-31`); `users` and `employee_rates` tables exist. No work-session (Start/Stop) table and no hours/earnings aggregation exist yet — this is what S-01 introduces.
- **Auth:** present — native `$_SESSION`, `require_login()`/`require_role()` (`src/session.php:23-43`), enforced on every endpoint.
- **Deploy / infra:** absent — no `.github/workflows/`, despite `tech-stack.md` naming GitHub Actions auto-deploy-on-merge as the intended workflow. Not blocking any slice below (see Parked).
- **Observability:** partial — global exception handler + `error_log()` (`src/bootstrap.php:4-7`); no external error tracking or metrics.

## Foundations

### F-01: Identity, roles, and rate history

- **Outcome:** (foundation) admin can create employee accounts and assign/update hourly rates (forward-only history); both roles log in; employees are isolated from each other's data.
- **Change ID:** auth-and-users
- **PRD refs:** FR-001, FR-002, FR-006, FR-010, FR-012
- **Unlocks:** S-01, S-02, S-03 — every slice in this milestone needs an authenticated, role-checked user and a current hourly rate to compute earnings against.
- **Prerequisites:** —
- **Parallel with:** —
- **Blockers:** —
- **Unknowns:** —
- **Risk:** Already implemented, reviewed, and archived (`context/archive/2026-12-01-auth-and-users/`) before this roadmap was generated — listed here only so every slice's dependency on it, and every FR it satisfies, is visible in one place.
- **Status:** done

## Slices

### S-01: Employee tracks a work session and sees today's hours/earnings

- **Outcome:** employee can click Start, work, click Stop, and immediately see their updated hours and earnings for today.
- **Change ID:** work-session-tracking
- **PRD refs:** US-01, FR-007, FR-008, FR-009, FR-011
- **Prerequisites:** F-01
- **Parallel with:** —
- **Blockers:** —
- **Unknowns:**
  - Should double clock-in (two overlapping Start sessions, e.g. across tabs/devices) be explicitly prevented? — Owner: user. Block: no (PRD's FR-007/008 resolution already ships MVP without an explicit guard; this only decides whether a hardening pass is needed later — see Open Roadmap Questions).
- **Risk:** This is the single biggest correctness risk in the product — the PRD's own guardrail says incorrect payroll numbers are worse than no app at all. Sequencing it first, alone, means any error in the hours/earnings math surfaces before S-02/S-03 build more logic on top of it.
- **Status:** done

### S-02: Employee sees own week/month hours and earnings

- **Outcome:** employee can see their own hours and earnings totals for the current week and the current month, not just today.
- **Change ID:** employee-week-month-totals
- **PRD refs:** FR-009, FR-011
- **Prerequisites:** S-01
- **Parallel with:** —
- **Blockers:** —
- **Unknowns:**
  - What day does the "week" start on for weekly aggregation (e.g. Monday vs. Sunday)? — Owner: user. Block: no (a reasonable default — ISO week, Monday start — can be assumed and corrected before this ships).
- **Risk:** Extends S-01's daily computation to wider windows; low risk once the daily math is proven, but week/month boundary handling needs an explicit, consistent rule so S-03's cross-employee figures (which reuse this logic) don't drift.
- **Status:** done

### S-03: Admin reviews payroll for all employees

- **Outcome:** admin opens one view and sees, for every employee, the daily work log, total hours per day, and calculated daily/weekly/monthly earnings, reflecting each employee's current rate — with employees who have no sessions in a period showing zero, not an error.
- **Change ID:** admin-payroll-review
- **PRD refs:** US-02, FR-003, FR-004, FR-005
- **Prerequisites:** S-01, S-02
- **Parallel with:** —
- **Blockers:** —
- **Unknowns:** —
- **Risk:** This is literally the admin's payroll figure — a bug here produces wrong pay, the PRD's worst-case guardrail. Sequenced last, after S-01 and S-02 have already proven the per-employee computation, so this slice reuses already-verified math across every employee rather than inventing its own.
- **Status:** done

## Backlog Handoff

| Roadmap ID | Change ID                  | Suggested issue title                                                                   | Ready for `/10x-plan` | Notes                                      |
| ---------- | --------------------------- | ----------------------------------------------------------------------------------------- | ---------------------- | ------------------------------------------- |
| F-01       | auth-and-users              | Ship identity, roles, and forward-only rate history                                       | no                     | Already shipped and archived               |
| S-01       | work-session-tracking       | Employee Start/Stop time tracking with live daily hours & earnings                        | yes                    | Run `/10x-plan work-session-tracking`       |
| S-02       | employee-week-month-totals  | Employee weekly/monthly hours & earnings view                                             | no                     | Blocked on S-01 landing first               |
| S-03       | admin-payroll-review        | Admin payroll review: daily logs, daily totals, day/week/month earnings for all employees | no                     | Blocked on S-01 and S-02 landing first      |

## Open Roadmap Questions

1. **Should double clock-in (two overlapping Start sessions, e.g. across tabs/devices) be explicitly prevented?** Raised during FR-007/008's Socratic round; deferred for MVP. Owner: user. Block: none roadmap-wide — S-01 ships on the MVP default (no explicit guard); revisit before hardening past MVP if cross-device double-booking turns out to be a real problem.

## Parked

- **Minimal CI/CD (lint/smoke gate + auto-deploy on merge)** — Why parked: `tech-stack.md` names GitHub Actions auto-deploy-on-merge as the intended workflow, and the baseline confirms it doesn't exist yet, but nothing in this milestone's slices is blocked by its absence; worth setting up before real payroll data goes live, not before.
- **Multi-workshop / multi-tenant support** — Why parked: PRD Non-Goals — this app serves one workshop only.
- **Payroll approval/lock workflow** — Why parked: PRD Non-Goals — the app shows computed earnings; no formal approve-and-lock process.
- **Rate-history browsing UI/endpoint** — Why parked: PRD Non-Goals — history is stored (F-01) but only the current rate is ever surfaced.
- **Break/pause tracking beyond separate sessions** — Why parked: PRD Non-Goals — breaks are just separate Start/Stop sessions, not a first-class concept.

## Milestone History

- **M-1: Time tracking and payroll calculation** (`time-tracking-and-payroll`) — closed 2026-12-02. Employee Start/Stop session tracking, employee-side week/month totals, and the admin's cross-employee payroll review all shipped and archived.

## Done

(Empty — `/10x-archive` appends here when a change's Change ID matches a roadmap item. F-01 was archived before this roadmap existed; its `done` status above is recorded directly from verified git history, not backfilled here.)

- **S-01: Employee tracks a work session and sees today's hours/earnings** — Archived 2026-12-02 → `context/archive/2026-12-02-work-session-tracking/`. Lesson: —.
- **S-02: employee can see their own hours and earnings totals for the current week and the current month, not just today.** — Archived 2026-12-02 → `context/archive/2026-12-02-employee-week-month-totals/`. Lesson: —.
- **S-03: admin opens one view and sees, for every employee, the daily work log, total hours per day, and calculated daily/weekly/monthly earnings, reflecting each employee's current rate — with employees who have no sessions in a period showing zero, not an error.** — Archived 2026-12-02 → `context/archive/2026-12-02-admin-payroll-review/`. Lesson: —.
