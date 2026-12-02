# Admin Payroll Review Implementation Plan

## Overview

Give the admin a payroll view covering US-02/FR-003/FR-004/FR-005: a cross-employee overview (every employee's today/week/month hours and earnings) and a drill-down into one selected employee's current-month daily work log. This is roadmap slice S-03, built directly on S-01 (`work-session-tracking`) and S-02 (`employee-week-month-totals`).

## Current State Analysis

`src/sessions.php` has `period_hours_and_earnings(PDO $pdo, int $userId, ?float $currentHourlyRate, string $start, string $end, ?array $activeSession): array`, returning one `['hours','earnings']` pair for one user over one `[start, end)` window, plus `current_day_bounds()`/`current_week_bounds()`/`current_month_bounds()`. `public/api/employee.php`'s `GET` handler inlines three calls to this function (today/week/month) for one employee — admin or self. `public/api/employees.php`'s `GET` lists every employee (`id, username, active, current_hourly_rate`, including inactive ones) with no hours/earnings. `public/admin/index.html` + `app.js` is the only admin page — employee CRUD only, no payroll data, no nav to any other page. No code anywhere groups sessions by day or aggregates across employees (confirmed via repo-wide search in `context/changes/admin-payroll-review/research.md`).

## Desired End State

Admin opens a new "Payroll" page from the existing Employees page and sees, for every employee (active or inactive), today/week/month hours and earnings. Clicking an employee's row shows that employee's current-month daily log below — one row per day with that day's hours and earnings. Today's figures (in both the overview and the daily log) include an active session's elapsed-so-far time, exactly as the employee's own view already does. An employee with no sessions in a period shows zero, not an error or a missing row; an employee who has never been assigned a rate shows `—` for earnings, same convention as the rest of the app.

Verification: with a seeded employee who has a mid-month rate change and sessions on both sides of it, the daily log's earnings for each day reflect that day's own rate, not a flat current-rate multiply; clocking an employee in and reloading the overview and the daily log both show the elapsed time growing consistently; an employee with zero sessions this month still appears in the overview with `0.00` hours, and (if selected) an empty daily log rather than an error.

### Key Discoveries:

- `src/sessions.php`'s `period_hours_and_earnings()` was explicitly built with this change in mind (`context/archive/2026-12-02-employee-week-month-totals/plan.md:23`): "the `$userId`-parameterized, date-range-generic shape chosen here is deliberately written with that second caller in mind." The roadmap's own S-03 risk note (`context/foundation/roadmap.md`) says this slice should "reuse already-verified math across every employee rather than inventing its own" — this plan follows that instruction literally rather than writing new rate-blending logic.
- `public/api/employee.php:33-56` currently inlines the today/week/month computation for one employee. This plan extracts that into a reusable `employee_summary()` so the cross-employee overview calls the exact same code path `employee.php` already uses, not a parallel copy — per research's recommendation and the roadmap's reuse instruction.
- The PRD draws a real line between FR-003 (one selected employee's daily drill-down, explicitly revised via a Socratic resolution from "all employees at once" to "admin selects an employee first") and FR-004/FR-005 (cross-employee totals). These are two query shapes and two UI sections, not one feature.
- Both query shapes (per-employee day-grouped `GROUP BY DATE(ws.ended_at)`, and a batched per-employee loop for the cross-employee totals) were tested live against the dev database during research and run cleanly under MySQL's `ONLY_FULL_GROUP_BY` mode — no new SQL idiom needed beyond the existing correlated-subquery rate lookup.
- `public/api/employees.php:15` already selects inactive employees without filtering (`SELECT id, username, active FROM users WHERE role = 'employee' ORDER BY username`) and `admin/app.js` already renders an "Inactive" badge for them — the new overview reuses this same unfiltered query so inactive employees' historical payroll stays visible, consistent with existing precedent.

## What We're NOT Doing

- No session-level (individual start/stop) log — the daily log shows one aggregate row per day, not a list of raw `work_sessions` rows (open question resolved: aggregate, not audit-trail).
- No date range picker or historical-month browsing — the daily log only ever shows the current calendar month; a prior month's log is out of scope for this change.
- No shared nav/header component — the new Payroll page is reached via a single link in `admin/index.html`'s topbar, not a new navigation system shared across admin pages.
- No CSV export, printing, or any payroll approval/lock workflow (PRD non-goal, out of scope for MVP).
- No change to rate-setting, rate history, or Start/Stop logic itself — `set_employee_rate()`, `current_rate()`, `start_session()`, `stop_session()`, and the `employee_rates`/`work_sessions` tables are unchanged.
- No archiving or hiding of deactivated employees from the payroll overview or employee selector — they remain visible indefinitely, same as `employees.php` already does today.
- No change to the still-open "double clock-in" question (PRD Open Question 2) — unrelated to this slice, scoped entirely to Start/Stop.

## Implementation Approach

Backend first: extract the existing per-employee today/week/month computation out of `employee.php` into a shared `employee_summary()` helper, and add a new day-grouped helper for the current-month daily log — both in `src/sessions.php`, both reusing the exact rate-blending and active-session-top-up idioms `period_hours_and_earnings()` already proved out. Then two new admin-only API endpoints: one that loops every employee through `employee_summary()` (the cross-employee overview), one that returns one employee's day-grouped current-month log. Frontend last, once the response shapes are settled: a new standalone `admin/payroll.html` page with two sections (overview table, then a daily-log section that populates when an overview row is clicked), reached via a new link from the existing Employees page.

## Critical Implementation Details

**Merging the active session into a day-grouped result.** The day-grouped SQL (`GROUP BY DATE(ws.ended_at)`) only ever produces rows for days with at least one *closed* session. If an employee's very first session of the day is still open (no closed sessions today yet), today simply won't appear in the SQL result at all — unlike `period_hours_and_earnings()`'s single-window case, where "today" is the whole window and the active-session top-up can just be added to the window's existing total. The new day-grouped helper must: run the day-grouped query first, then — if an active session exists and today falls within the query's `[start, end)` — either add the elapsed time to today's row if the SQL already produced one, or synthesize a new today row if it didn't, and finally re-sort by date (a synthesized row appended at insert time won't necessarily sort correctly otherwise). Reuse `UNIX_TIMESTAMP(started_at)` from `active_session()` for the elapsed-time source (the F1 fix from `employee-week-month-totals`'s impl-review, commit `8be5791`) — do not reintroduce `strtotime()` on a MySQL-local timestamp string.

```php
$days = []; // keyed by 'Y-m-d' => ['date' => ..., 'hours' => float, 'earnings' => ?float]
foreach ($rows as $row) {
    $days[$row['day']] = [
        'date' => $row['day'],
        'hours' => (float) $row['hours'],
        'earnings' => $currentHourlyRate !== null
            ? ($row['earnings'] !== null ? (float) $row['earnings'] : 0.0)
            : null,
    ];
}

if ($activeSession !== null) {
    $now = time();
    $startTs = strtotime($start);
    $endTs = strtotime($end);

    if ($now >= $startTs && $now < $endTs) {
        $todayKey = date('Y-m-d');
        $elapsedHours = ($now - (int) $activeSession['started_at_unix']) / 3600.0;

        if (!isset($days[$todayKey])) {
            $days[$todayKey] = ['date' => $todayKey, 'hours' => 0.0, 'earnings' => $currentHourlyRate !== null ? 0.0 : null];
        }

        $days[$todayKey]['hours'] += $elapsedHours;

        if ($currentHourlyRate !== null) {
            $days[$todayKey]['earnings'] += $elapsedHours * $currentHourlyRate;
        }
    }
}

ksort($days);

return array_values($days);
```

## Phase 1: Shared backend helpers

### Overview

Extract the per-employee today/week/month computation already inline in `employee.php` into a reusable function, and add the new day-grouped current-month helper — both in `src/sessions.php`.

### Changes Required:

#### 1. Shared per-employee summary helper

**File**: `src/sessions.php`

**Intent**: Pull `employee.php`'s existing today/week/month computation (currently three inline `period_hours_and_earnings()` calls plus `clocked_in_since`) out into one reusable function, so the new cross-employee overview endpoint calls the exact same already-verified code path instead of duplicating it — per the roadmap's explicit "reuse already-verified math" instruction for this slice.

**Contract**: `function employee_summary(PDO $pdo, int $userId, ?float $currentHourlyRate, ?array $activeSession): array` — returns `['hours_today' => float, 'earnings_today' => ?float, 'hours_week' => float, 'earnings_week' => ?float, 'hours_month' => float, 'earnings_month' => ?float, 'clocked_in_since' => ?string]`. Internally calls `current_day_bounds()`/`current_week_bounds()`/`current_month_bounds()` and `period_hours_and_earnings()` exactly as `employee.php` currently does inline; `$activeSession` is passed in by the caller (its own `active_session()` result) so neither caller re-queries it three times.

#### 2. Day-grouped current-month helper

**File**: `src/sessions.php`

**Intent**: Produce the day-by-day breakdown FR-003's daily log needs, using the same per-session historical-rate correlated subquery `period_hours_and_earnings()` already uses, grouped by day instead of collapsed into one window total.

**Contract**: `function daily_hours_and_earnings(PDO $pdo, int $userId, ?float $currentHourlyRate, string $start, string $end, ?array $activeSession): array` — returns a list of `['date' => 'Y-m-d', 'hours' => float, 'earnings' => ?float]`, ascending by date, one entry per day with at least one closed session in `[start, end)`, merged with today's active-session top-up per Critical Implementation Details. Earnings nullability follows the same `$currentHourlyRate !== null` gate as `period_hours_and_earnings()`.

#### 3. Refactor `employee.php` onto the shared helper

**File**: `public/api/employee.php`

**Intent**: Replace the inline today/week/month computation with a call to `employee_summary()`, so this endpoint and the new overview endpoint share one code path. Response shape and values must stay observably identical to before this change.

**Contract**: `GET` handler computes `$active = active_session(...)` and `$hourlyRate = current_rate(...)` as before, calls `$summary = employee_summary($pdo, $id, $hourlyRate, $active)`, and builds the JSON response from `$summary`'s fields plus `id/username/role/active/current_hourly_rate` exactly as today.

### Success Criteria:

#### Automated Verification:

- `php -l` passes on `src/sessions.php` and `public/api/employee.php`

#### Manual Verification:

- `employee_summary()`'s output for a seeded test employee matches `employee.php`'s pre-refactor output exactly for the same stored sessions (regression check)
- `daily_hours_and_earnings()` against a test employee with a mid-month rate change and sessions on both sides of it returns per-day earnings that reflect each day's own rate, not a flat current-rate multiply
- A test employee with an active (not yet stopped) session, and no closed sessions yet today, produces a synthesized "today" row with the elapsed hours, correctly sorted into date order among any prior days in the result
- A test employee with zero sessions this month returns an empty list from `daily_hours_and_earnings()`, not an error

---

## Phase 2: Admin API endpoints

### Overview

Two new admin-only endpoints built on Phase 1's helpers: one cross-employee overview, one per-employee daily log.

### Changes Required:

#### 1. Cross-employee payroll overview

**File**: `public/api/payroll-overview.php`

**Intent**: Surface every employee's today/week/month hours and earnings in one response, for the FR-004/FR-005 overview table — reusing `employees.php`'s existing unfiltered employee query (inactive employees included) and `employee_summary()` for the per-employee figures.

**Contract**: `GET` (admin-only via `require_role('admin')`). Queries `SELECT id, username, active FROM users WHERE role = 'employee' ORDER BY username` (same as `employees.php:15`), and for each row computes `current_rate()`, `active_session()`, and `employee_summary()`. Returns a JSON array of `{id, username, active, current_hourly_rate, hours_today, earnings_today, hours_week, earnings_week, hours_month, earnings_month, clocked_in_since}`.

#### 2. Per-employee daily log

**File**: `public/api/payroll-log.php`

**Intent**: Surface one employee's current-month daily breakdown for the FR-003 drill-down, scoped to the admin role (an employee cannot use this to see another employee's log — unlike `employee.php`, this endpoint has no "or self" branch since it's an admin-only payroll tool).

**Contract**: `GET` requires `require_role('admin')` and a positive-integer `id` query param (400 if missing/invalid, matching `employee.php`'s existing validation pattern; 404 if no such user). Computes `current_rate()`, `active_session()`, `current_month_bounds()`, and calls `daily_hours_and_earnings()`. Returns `{id, username, active, current_hourly_rate, days: [{date, hours, earnings}, ...]}`.

### Success Criteria:

#### Automated Verification:

- `php -l` passes on both new files
- With `php -S localhost:8000 -t public` running: `GET /api/payroll-overview.php` as a logged-in admin returns `200` with one entry per employee (including any inactive ones), each with all nine fields present; as a logged-in employee (non-admin) returns `403`
- `GET /api/payroll-log.php?id=<id>` as admin returns `200` with `days` present (possibly empty); missing/non-numeric `id` returns `400`; nonexistent `id` returns `404`; as a non-admin employee returns `403`

#### Manual Verification:

- An employee with zero sessions this month appears in the overview with `0.00` for every hours field and `—`-renderable (`null`) or `0.00` earnings per the existing never-rated-vs-rated convention, not an error or a missing row
- `payroll-overview.php`'s per-employee figures match what `employee.php?id=<that id>` already reports for the same employee (cross-check against the already-shipped endpoint)

---

## Phase 3: Frontend

### Overview

A new standalone admin page showing the overview table and, on selecting an employee, their current-month daily log — reached via a link from the existing Employees page.

### Changes Required:

#### 1. Payroll page

**File**: `public/admin/payroll.html`, `public/admin/payroll.js`

**Intent**: Render the overview table (one row per employee, all nine fields from `payroll-overview.php`, inactive employees shown with the same "Inactive" badge convention `admin/app.js` already uses) and, below it, a daily-log section that populates when an overview row is clicked, fetching `payroll-log.php?id=<id>` and rendering one row per day (`date`, `hours`, `earnings`).

**Contract**: Follows the existing `admin/index.html` + `app.js` structure (topbar with logout, `<main>`, `.card`/`table-wrap` sections, `requireAdmin()` guard). Earnings cells use the same `value ?? '—'` null-guard convention already used in `admin/app.js:29` and `employee/app.js:26`. Hours cells always render a number (never null, per the existing convention).

#### 2. Link from the Employees page

**File**: `public/admin/index.html`

**Intent**: Give the admin a way to reach the new page — there is no shared nav component in this codebase, so this is the minimal addition that makes the new page reachable.

**Contract**: Add one link/button in the topbar (alongside the existing logout button) pointing to `payroll.html`.

### Success Criteria:

#### Manual Verification:

- Logging in as admin and clicking the new link reaches the payroll overview, showing every employee (including any inactive one) with today/week/month hours and earnings
- Clicking an employee row shows that employee's current-month daily log below, one row per day
- Clocking an employee in (via the employee-side page, in another session) and reloading the admin overview shows that employee's "today" hours/earnings grow, consistent with what the employee's own page shows at the same moment
- A test employee with a mid-month rate change shows the daily log's earnings correctly blending the old and new rate across the relevant days, not a flat current-rate multiply
- Usable at a ~375px-wide mobile viewport, consistent with the existing admin page's responsive styling

---

## Testing Strategy

### Unit Tests:

No test runner exists in this stack — `employee_summary()` and `daily_hours_and_earnings()` are verified manually against a seeded test employee with a deliberate mid-month rate change, same approach as `period_hours_and_earnings()` was in `employee-week-month-totals`.

### Integration Tests:

The `curl`-against-`php -S` sequences in Phase 2's Automated Verification are the closest equivalent to an integration test available without adding tooling.

### Manual Testing Steps:

1. Seed a test employee with an old rate, then a newer rate partway through the current month, and closed sessions on both sides of that boundary.
2. Fetch `payroll-overview.php` as admin and confirm that employee's week/month earnings blend both rates.
3. Fetch `payroll-log.php?id=<id>` and confirm each day's earnings reflect that day's own rate.
4. Clock that employee in, re-fetch both endpoints, and confirm today's figures grow consistently with what `employee.php?id=<id>` reports for the same employee at the same moment.
5. Log in as admin in a browser, open the new Payroll page, click through to an employee's daily log, and confirm the full flow end-to-end, including at a 375px viewport.

## Performance Considerations

`payroll-overview.php` loops `employee_summary()` (three `period_hours_and_earnings()` calls each) once per employee — at this app's declared scale (`target_scale: users: small, qps: low`, `prd.md:8-11`; 5 employees in the current dev database), this is a handful of small, fully index-covered queries per page load, not a performance concern. Research tested a single batched cross-employee query as an alternative and found it degrades to a full table scan with no measurable benefit at this data volume — the per-employee loop is simpler, reuses `employee_summary()` unchanged, and is the right choice at this scale. `daily_hours_and_earnings()`'s `GROUP BY DATE(ws.ended_at)` query is bounded to one employee's current month and is fully covered by the existing `idx_user_ended` index.

## Migration Notes

None — no schema changes. This plan only adds read logic over `work_sessions` and `employee_rates`, both already fully populated by prior changes.

## References

- Roadmap: `context/foundation/roadmap.md` (S-03)
- Research: `context/changes/admin-payroll-review/research.md`
- PRD: `context/foundation/prd.md` (US-02, FR-003, FR-004, FR-005)
- Prior implementation: `context/archive/2026-12-02-employee-week-month-totals/plan.md`

## Progress

> Convention: `- [ ]` pending, `- [x]` done. Append ` — <commit sha>` when a step lands. Do not rename step titles.

### Phase 1: Shared backend helpers

#### Automated

- [x] 1.1 `php -l` passes on `src/sessions.php` and `public/api/employee.php` — 9a0907b

#### Manual

- [x] 1.2 `employee_summary()`'s output matches `employee.php`'s pre-refactor output exactly for the same stored sessions (regression check) — 9a0907b
- [x] 1.3 `daily_hours_and_earnings()` against a mid-month rate change returns per-day earnings reflecting each day's own rate — 9a0907b
- [x] 1.4 An active session with no closed sessions yet today produces a correctly-sorted synthesized "today" row — 9a0907b
- [x] 1.5 A test employee with zero sessions this month returns an empty list, not an error — 9a0907b

### Phase 2: Admin API endpoints

#### Automated

- [x] 2.1 `php -l` passes on both new files — 555fba6
- [x] 2.2 `payroll-overview.php` returns 200/all employees for admin, 403 for non-admin — 555fba6
- [x] 2.3 `payroll-log.php` returns 200/days for admin, 400 on bad id, 404 on missing id, 403 for non-admin — 555fba6

#### Manual

- [x] 2.4 An employee with zero sessions this month appears in the overview with zeroed fields, not an error or missing row — 555fba6
- [x] 2.5 `payroll-overview.php`'s per-employee figures match `employee.php?id=<id>` for the same employee — 555fba6

### Phase 3: Frontend

#### Manual

- [x] 3.1 Payroll overview reachable from the Employees page and shows every employee including inactive ones — 4a29587
- [x] 3.2 Clicking an employee row shows their current-month daily log — 4a29587
- [x] 3.3 Clocking in and reloading shows today's figures grow consistently between admin and employee views — 4a29587
- [x] 3.4 A mid-month rate change is reflected correctly in the daily log after reload — 4a29587
- [x] 3.5 Usable at ~375px viewport width — 4a29587
