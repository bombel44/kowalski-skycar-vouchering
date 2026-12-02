# Employee Week/Month Hours & Earnings — Plan Brief

> Full plan: `context/changes/employee-week-month-totals/plan.md`
> Research: `context/changes/employee-week-month-totals/research.md`

## What & Why

Extend the employee's own profile view to show hours and earnings for the current week and current month, alongside the already-shipped "today" figures. This is roadmap slice S-02, the natural next step after S-01 (`work-session-tracking`), and it's the piece that first makes the insert-only rate-history design actually pay off: week/month earnings must reflect the rate that was active when each session happened, not just whatever rate is current right now.

## Starting Point

`src/sessions.php`'s `todays_summary()` computes "today's" hours/earnings using a single scalar rate and a day-boundary filter. `employee.php`'s `GET` response already returns `hours_today`/`earnings_today`/`clocked_in_since`, rendered by `app.js`'s `loadProfile()`. No week/month computation exists, and no new table is needed — `work_sessions` already has everything required.

## Desired End State

The employee's profile page shows today's, this week's, and this month's hours and earnings together. If an admin changes the employee's rate partway through the week or month, the week/month earnings correctly blend the old and new rate across the relevant sessions, rather than silently repricing the whole period at one rate.

## Key Decisions Made

| Decision | Choice | Why (1 sentence) | Source |
| --- | --- | --- | --- |
| Rate used for week/month earnings | Per-session historical rate (each session priced at the rate effective when it happened) | Matches the PRD's correctness guardrail and is the whole reason `employee_rates` is an insert-only history table | Plan |
| Week start day | Monday (ISO week) | Standard convention, and the default the roadmap itself already recommended | Plan |
| Function shape | One generic `period_hours_and_earnings()` reused for day/week/month (supersedes `todays_summary()`) | S-03 is expected to reuse this exact primitive; three near-duplicate functions would fork the per-session-rate logic | Plan |

## Scope

**In scope:**
- `src/sessions.php`: `period_hours_and_earnings()` (per-session historical rate), `current_day_bounds()`/`current_week_bounds()`/`current_month_bounds()`; removes `todays_summary()`
- `public/api/employee.php`: GET response gains `hours_week`/`earnings_week`/`hours_month`/`earnings_month`; today-fields now sourced from the new function
- `public/employee/index.html`/`app.js`: render the two new windows

**Out of scope:**
- Admin-side week/month review (roadmap slice S-03)
- Browsing arbitrary past weeks/months — only the *current* week and month
- Any change to how rates are set or stored

## Architecture / Approach

Backend helper first (the API and UI both depend on its shape), then the API extension, then the UI. The key architectural move: `todays_summary()` is **replaced**, not kept alongside a new function — the chosen "one reusable function" design means today/week/month all go through the same per-session-rate aggregation, parameterized only by a `[start, end)` range. An active session's elapsed time provisionally counts toward all three windows at once, since "now" is always inside today, this week, and this month simultaneously.

## Phases at a Glance

| Phase | What it delivers | Key risk |
| --- | --- | --- |
| 1. Shared PHP helper | Generic window function + boundary helpers, removes `todays_summary()` | Must reproduce "today" byte-for-byte via the new path — this is a refactor of already-shipped, reviewed code, not purely additive |
| 2. API endpoint | `employee.php` GET gains 4 new fields | Earnings must correctly blend per-session rates, not apply one rate across the whole period |
| 3. Frontend | Week/month shown alongside today | Must stay consistent across clock-in/out and rate changes |

**Prerequisites:** `work-session-tracking` (done — archived; `work_sessions` table and today's computation already exist).
**Estimated effort:** 3 phases, smaller than `work-session-tracking` (no migration needed).

## Open Risks & Assumptions

- Assumes "month" means calendar month (1st to last day) — no PRD/roadmap signal suggests otherwise, so this wasn't asked as an interview question, just applied as the only reading anyone has written down.
- The regression requirement (Phase 1, criterion 1.5) is the main risk: "today" must behave identically after the refactor, verified by direct comparison against the old function's output on the same data before it's removed.

## Success Criteria (Summary)

- An employee sees today's, this week's, and this month's hours/earnings together, consistently updated by clocking in/out.
- Week/month earnings correctly blend per-session historical rates across a mid-period rate change — never a flat current-rate multiply.
- A session straddling a week or month boundary lands entirely in the period containing its end time, never split.
