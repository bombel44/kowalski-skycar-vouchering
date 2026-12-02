# Work Session Tracking — Plan Brief

> Full plan: `context/changes/work-session-tracking/plan.md`

## What & Why

Let an employee click Start to begin a work session and Stop to end it, with the system immediately showing that employee's computed hours and earnings for today. This is the north star slice of the "Time tracking and payroll calculation" roadmap milestone — the smallest end-to-end flow that proves the core Start/Stop → hours → earnings computation is correct, since nothing else in the milestone matters if this loop is wrong.

## Starting Point

`auth-and-users` already shipped identity, roles, and forward-only hourly rates (`users`, `employee_rates`, shared `src/` helpers, 5 REST endpoints). No work-session storage or hours/earnings computation exists yet — `public/employee/index.html` even carries a placeholder comment marking exactly where this feature lands.

## Desired End State

An employee logs in and sees either a Start button or, if already clocked in, a Stop button plus "clocked in since HH:MM" and their current hours/earnings for today. Starting, stopping, and reloading all show consistent, correct figures — including for a session that happens to cross midnight.

## Key Decisions Made

| Decision | Choice | Why (1 sentence) | Source |
| --- | --- | --- | --- |
| Redundant Start | Return `409`, no new row | Matches the existing endpoint convention (409 on conflicting state) and makes the no-duplicate guarantee explicit and testable | Plan |
| Midnight-crossing session | Attribute the whole session to the Stop day | Matches how timesheet systems typically treat an overnight shift and needs no splitting logic | Plan |
| Forgotten/long-running Stop | No cap — just surface "clocked in since HH:MM" | Matches the PRD's deliberately minimal MVP posture (same category as no break/pause handling, no approval workflow) | Plan |
| Double clock-in across devices | Not prevented at the DB level (app-level check only) | PRD Open Question 2 explicitly defers this for MVP | Research (PRD) |
| API shape | Two verb-action endpoints (`clock-in.php`/`clock-out.php`) + extend existing `employee.php` GET | Mirrors the established `login.php`/`logout.php` idiom and avoids a second round-trip for a resource the page already fetches | Plan |

## Scope

**In scope:**
- `work_sessions` table (one row per session, `ended_at` nullable while active)
- `src/sessions.php`: start/stop/active-session/today's-totals logic
- `public/api/clock-in.php`, `public/api/clock-out.php`
- `employee.php` GET response extended with `hours_today`, `earnings_today`, `clocked_in_since`
- Employee profile page: Start/Stop button, today's hours/earnings display

**Out of scope:**
- Admin review of sessions/logs (roadmap slice S-03)
- Employee's own week/month totals (roadmap slice S-02)
- DB-level double-clock-in prevention across devices (PRD Open Question 2, deferred)
- Any cap/auto-close on long-running sessions
- Break/pause as a first-class concept

## Architecture / Approach

Schema → helpers → endpoints → frontend, the same sequence `auth-and-users` used. `src/sessions.php` centralizes the day-attribution and active-session rules (mirroring `src/auth.php`'s role), so the two new thin endpoints and the extended `employee.php` response all share one source of truth for "what counts as today."

## Phases at a Glance

| Phase | What it delivers | Key risk |
| --- | --- | --- |
| 1. Schema | `work_sessions` migration | Table shape needs to support day-attribution cleanly (nullable `ended_at`, indexed on both timestamps) |
| 2. Shared PHP helpers | `src/sessions.php` (start/stop/active/today's totals) | Day-attribution and active-session-elapsed-time math is the single biggest correctness risk in the product |
| 3. API endpoints | `clock-in.php`, `clock-out.php`, extended `employee.php` GET | 409/no-op semantics must match the PRD's acceptance criteria exactly |
| 4. Frontend | Start/Stop + today's hours/earnings on employee page | Button state must always reflect `clocked_in_since` — never show both Start and Stop |

**Prerequisites:** `auth-and-users` (done — identity, roles, rates already exist and are enforced).
**Estimated effort:** 4 phases, following the same shape as `auth-and-users`' first 4 phases.

## Open Risks & Assumptions

- Assumes "today" means the server's local calendar date — the PRD doesn't specify a timezone, and the workshop is a single physical location, so server-local time is the reasonable default.
- The active-session check in `clock-in.php` is check-then-insert, not DB-enforced — acceptable per PRD Open Question 2's explicit MVP deferral, but worth revisiting if cross-device double-booking turns out to be a real problem later.

## Success Criteria (Summary)

- An employee can Start, work, Stop, and immediately see correct hours/earnings for today, with no page reload.
- A redundant Start is rejected (409) and a redundant Stop is a safe no-op — exactly matching the PRD's acceptance criteria for US-01.
- A session crossing midnight is attributed entirely and correctly to the day it ends on.
