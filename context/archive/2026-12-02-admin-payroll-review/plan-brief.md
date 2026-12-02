# Admin Payroll Review — Plan Brief

> Full plan: `context/changes/admin-payroll-review/plan.md`
> Research: `context/changes/admin-payroll-review/research.md`

## What & Why

Admins currently have no way to see hours or earnings for anyone but themselves logging in as an employee — `admin/index.html` only manages employee accounts (create, rename, rate, active toggle). This change adds the payroll-review view the PRD's US-02/FR-003/FR-004/FR-005 require: a cross-employee today/week/month overview, and a drill-down into one employee's current-month daily log.

## Starting Point

`src/sessions.php`'s `period_hours_and_earnings()` already computes one user's hours/earnings over one `[start, end)` window using per-session historical rates (built in `employee-week-month-totals` specifically so this change could reuse it). `employee.php` calls it three times inline for one employee's own today/week/month. No code anywhere groups sessions by day or aggregates across employees, and there's no admin page beyond employee management — no nav exists between admin pages yet.

## Desired End State

Admin opens a new "Payroll" page (linked from the Employees page) and sees every employee — active or inactive — with today/week/month hours and earnings. Clicking an employee shows their current-month daily log below, one row per day. Today's figures update live, consistent with what the employee sees on their own page at the same moment.

## Key Decisions Made

| Decision | Choice | Why (1 sentence) | Source |
|---|---|---|---|
| Daily log granularity | One aggregate row per day, not individual sessions | Reuses the tested `GROUP BY DATE(ended_at)` query shape; PRD never asks for session-level audit detail | Plan (interview) |
| Page structure | One standalone `payroll.html` with two sections (overview + drill-down), no shared nav | Matches PRD's "one work-logs view" framing; avoids building nav infrastructure nothing else needs yet | Plan (interview) |
| Daily log date range | Current calendar month only | Matches the day/week/month convention already used everywhere else in the app; no pagination needed | Plan (interview) |
| In-progress sessions | Shown consistently in both views | Admin's numbers must agree with what the employee's own page already shows at the same moment | Plan (interview) |
| Inactive employees | Stay visible in overview and selector | Payroll correctness requires reviewing a departed employee's final pay period; matches `employees.php`'s existing unfiltered query | Plan (interview) |
| Cross-employee query shape | Loop `employee_summary()` per employee, not one batched query | Tested live: the batched alternative degrades to a full table scan with no benefit at this app's declared scale | Research |
| Rate used for historical figures | Per-session historical rate (not `current_rate()`) | Consistent with S-02's precedent and the already-resolved forward-only rate-history decision; PRD's "currently assigned rate" wording is imprecise, not a directive to revert | Research |

## Scope

**In scope:**
- Cross-employee overview endpoint + table (today/week/month hours & earnings, every employee)
- Per-employee current-month daily log endpoint + drill-down UI
- A shared `employee_summary()` helper extracted from `employee.php`, reused by both the existing endpoint and the new overview
- A link from the Employees page to the new Payroll page

**Out of scope:**
- Individual session-level (start/stop) audit log
- Historical month browsing / date picker beyond the current month
- Shared nav/header component across admin pages
- CSV export, printing, or payroll approval/lock workflow
- Any change to rate-setting, rate history, or Start/Stop logic
- Hiding/archiving deactivated employees from payroll views
- The still-open "double clock-in" question (unrelated, scoped to Start/Stop)

## Architecture / Approach

Backend first: extract `employee.php`'s inline today/week/month logic into `employee_summary()`, and add `daily_hours_and_earnings()` for the day-grouped case — both in `src/sessions.php`, both reusing `period_hours_and_earnings()`'s proven rate-blending and active-session-top-up idioms. Two new admin-only endpoints (`payroll-overview.php`, `payroll-log.php`) sit on top of these helpers. The frontend is a new standalone page following the existing `admin/index.html` + `app.js` structure, with no new shared components.

## Phases at a Glance

| Phase | What it delivers | Key risk |
|---|---|---|
| 1. Shared backend helpers | `employee_summary()` + `daily_hours_and_earnings()` in `src/sessions.php`; `employee.php` refactored onto the shared helper | Refactoring already-shipped, already-reviewed `employee.php` code — mitigated by an explicit regression check against its pre-refactor output |
| 2. Admin API endpoints | `payroll-overview.php` + `payroll-log.php` | Merging an active session into a day-grouped result (today may have no closed sessions yet) — handled explicitly in the plan's Critical Implementation Details |
| 3. Frontend | `admin/payroll.html` + `payroll.js`, linked from the Employees page | None significant — follows existing page structure closely |

**Prerequisites:** S-01 (`work-session-tracking`) and S-02 (`employee-week-month-totals`), both already archived/done.
**Estimated effort:** ~1 session across 3 phases, consistent with S-02's pace.

## Open Risks & Assumptions

- The day-grouped query's "merge today's active session" logic is new (not a copy of an existing pattern) — Phase 1's manual verification specifically tests the case where today has no closed sessions yet, to catch a missed-row or mis-sorted bug before it reaches the frontend.
- Refactoring `employee.php` carries some risk since it's already-shipped, reviewed code — bounded by an explicit before/after regression check in Phase 1.

## Success Criteria (Summary)

- Admin can see every employee's today/week/month hours and earnings in one place, including employees with zero sessions (shown as zero, not an error) and inactive employees (still visible).
- Admin can drill into any employee's current-month daily log and see each day's hours/earnings correctly priced at that day's own historical rate.
- Numbers stay consistent with what employees see on their own page at the same moment, including while someone is actively clocked in.
