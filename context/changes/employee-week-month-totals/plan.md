# Employee Week/Month Hours & Earnings Implementation Plan

## Overview

Extend the employee's own profile view so it shows hours and earnings for the current week and current month, alongside the already-implemented "today" figures. This is roadmap slice S-02, building directly on S-01 (`work-session-tracking`).

## Current State Analysis

`src/sessions.php:57-83` has `todays_summary()`, which computes "today's" hours/earnings for one employee using a single scalar hourly rate (`current_rate()`) and a day-boundary filter (`DATE(ended_at) = CURDATE()`). `public/api/employee.php`'s `GET` handler calls it once and returns a flat response (`current_hourly_rate, hours_today, earnings_today, clocked_in_since`). `public/employee/app.js`'s `loadProfile()` renders those fields with `.toFixed(2)` and an `HH:MM` clocked-in-since indicator. No week/month computation exists yet, and no new database table or migration is needed — `work_sessions` already stores every session's `started_at`/`ended_at` with indexes on both columns.

## Desired End State

An employee's own profile page shows, alongside today's figures, their hours and earnings for the current ISO week (Monday–Sunday) and current calendar month. Week/month earnings reflect the hourly rate that was actually in effect when each session happened — not a blanket current-rate multiply — so a mid-period rate change doesn't retroactively misstate earnings for days before or after it.

Verification: with a seeded employee who has two different `employee_rates` rows (an old rate and a newer one, `effective_from` a few days apart) and sessions on both sides of that boundary, the week/month earnings total correctly reflects each session's own rate, not a single rate applied across the whole period; a session inserted to straddle a week or month boundary lands entirely in the period containing its `ended_at`, never split.

### Key Discoveries:

- `src/sessions.php:57-83` (`todays_summary()`) is being **superseded, not kept alongside a new function** — per the chosen "one reusable function" design, keeping it would duplicate the per-session-rate aggregation logic this plan introduces. `public/api/employee.php`'s today-fields computation is refactored to use the new function too, so "today" behavior must stay observably identical after this change (same values for the same inputs) even though the code path underneath it changes.
- `src/auth.php:66-79` (`current_rate()`) only answers "what's the rate right now" — there is no existing per-session or as-of-a-date rate lookup anywhere in the codebase; this plan's per-session historical-rate earnings calculation is the first time this codebase computes earnings any way other than a single scalar multiply.
- The "whole session attributes to the day containing its `ended_at`, never split" rule from `work-session-tracking`'s plan generalizes directly to week/month: a session is attributed entirely to whichever week/month contains its `ended_at`, with no new logic beyond widening the boundary filter from a single day to a `[start, end)` range.
- An active (not-yet-stopped) session's elapsed-so-far time provisionally belongs to **every** current window simultaneously (today, this week, this month) — "now" is always inside all three by construction, so the existing day-level provisional-elapsed logic generalizes with no clipping to window edges.
- `context/foundation/roadmap.md`'s S-03 (admin payroll review) lists this change as a prerequisite and is expected to reuse whatever function this plan builds — the `$userId`-parameterized, date-range-generic shape chosen here is deliberately written with that second caller in mind.

## What We're NOT Doing

- Admin-side review of any employee's week/month totals — that's roadmap slice S-03 (`admin-payroll-review`), not this plan.
- A UI or endpoint to browse arbitrary past weeks/months (e.g. "last week," "March") — only the *current* week and *current* month are shown, same scope as the PRD's "current day, week, and month."
- Any change to how rates are set or stored — `src/auth.php`'s `set_employee_rate()`/`current_rate()` and the insert-only `employee_rates` table are unchanged; this plan only adds a new way of *reading* that existing history.
- Any cap, warning, or special handling for a session that spans more than one week or month boundary beyond simple whole-session attribution to the period containing `ended_at` — same scope boundary as the day-level rule already shipped.

## Implementation Approach

Backend helper first, since the API and UI both depend on its exact shape. `src/sessions.php` gains one generic `period_hours_and_earnings()` function (parameterized on a `[start, end)` range) instead of three near-duplicate day/week/month functions, per the chosen design — this also means `todays_summary()` is removed and `employee.php`'s existing "today" computation is refactored onto the new function rather than left untouched, so Phase 1 and Phase 2 together constitute a careful refactor of already-shipped, already-reviewed code, not a purely additive change. The per-session historical-rate lookup lives as an inline correlated SQL subquery inside the new function (not a separate reusable PHP function), since no other caller needs it standalone. Frontend last, once the API shape is settled.

## Critical Implementation Details

**Per-session historical rate, not a single scalar.** Closed-session earnings are computed per-session, each using the `employee_rates` row with the latest `effective_from <= that session's ended_at` — a correlated subquery, structurally the same "anchor on a boundary, don't trust most-recently-inserted" idiom as `current_rate()`, just parameterized per-row instead of on `NOW()`:

```sql
SELECT
  COALESCE(SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at)), 0) / 3600.0 AS hours,
  SUM(
    TIMESTAMPDIFF(SECOND, started_at, ended_at) / 3600.0 *
    (SELECT er.hourly_rate FROM employee_rates er
     WHERE er.user_id = ws.user_id AND er.effective_from <= ws.ended_at
     ORDER BY er.effective_from DESC LIMIT 1)
  ) AS earnings
FROM work_sessions ws
WHERE ws.user_id = ? AND ws.ended_at IS NOT NULL AND ws.ended_at >= ? AND ws.ended_at < ?
```

Note `earnings` here is deliberately **not** wrapped in `COALESCE(...,0)` — if `$currentHourlyRate` passed into the function is `null` (no rate ever assigned), the function must return `earnings => null` for the whole period, preserving the existing null-means-no-rate convention `employee.php` already relies on, rather than silently reporting `0`. Gate the earnings figure on `$currentHourlyRate !== null` in PHP after running the query, not by COALESCE-ing the SQL result to zero.

**Active-session provisional contribution, added uniformly.** If an active session exists and `NOW()` falls within `[start, end)` (true for all three "current" windows by construction), add its full elapsed time (`time() - strtotime($active['started_at'])`, matching the already-shipped day-level idiom — not clipped to `$start`) to `hours`, and that same elapsed time times `$currentHourlyRate` (the *current* rate — there is no "historical" rate for a session that hasn't ended yet) to `earnings`.

**Monday-start ISO week boundary.** `date('N')` gives ISO day-of-week (1=Monday..7=Sunday); subtracting `(N-1)` days from today's date gives the week's Monday:

```php
$isoDow = (int) date('N');
$weekStart = date('Y-m-d 00:00:00', strtotime('-' . ($isoDow - 1) . ' days'));
$weekEnd = date('Y-m-d 00:00:00', strtotime($weekStart . ' +7 days'));
```

## Phase 1: Shared PHP helper

### Overview

Add the generic window-based hours/earnings function and the three boundary helpers it's called with; remove the now-superseded `todays_summary()`.

### Changes Required:

#### 1. Generic period hours/earnings function

**File**: `src/sessions.php`

**Intent**: Replace `todays_summary()` with one function reusable for day, week, and month, using per-session historical rates for closed sessions and a uniform active-session provisional contribution — per the chosen design, so S-03 can later call the exact same primitive.

**Contract**: `function period_hours_and_earnings(PDO $pdo, int $userId, ?float $currentHourlyRate, string $start, string $end, ?array $activeSession): array` — returns `['hours' => float, 'earnings' => ?float]`. Closed-session aggregation and the earnings-nullability rule are exactly as shown in Critical Implementation Details. `$activeSession` is the caller's own `active_session()` result (passed in so three calls in the same request don't each re-query it); its provisional contribution is added per Critical Implementation Details.

#### 2. Day/week/month boundary helpers

**File**: `src/sessions.php`

**Intent**: Encapsulate the Monday-start-week and calendar-month policy decisions in one place each, so `employee.php` stays a thin caller and any future change to the week-start convention touches one function.

**Contract**: `function current_day_bounds(): array`, `function current_week_bounds(): array` (Monday-start ISO week, per Critical Implementation Details), `function current_month_bounds(): array` (calendar month, 1st to 1st-of-next-month) — each returns `[string $start, string $end]` as `DATETIME`-formatted strings, no `$pdo` needed.

#### 3. Remove the superseded function

**File**: `src/sessions.php`

**Intent**: `todays_summary()` is fully replaced by `period_hours_and_earnings()` called with `current_day_bounds()`; keeping both would duplicate the per-session-rate aggregation logic.

**Contract**: Delete `todays_summary()` and its single-scalar-rate, day-only logic.

### Success Criteria:

#### Automated Verification:

- `php -l src/sessions.php` reports "No syntax errors detected"

#### Manual Verification:

- Against a seeded test employee with two `employee_rates` rows (old rate, then a newer rate with `effective_from` a few days later) and one closed session on each side of that boundary, calling `period_hours_and_earnings()` over a range spanning both sessions returns an `earnings` total equal to each session's own hours times its own period's rate — not both sessions priced at the same (old or new) rate
- Calling `current_week_bounds()` on a known date confirms the returned start is that week's Monday at `00:00:00` and the end is the following Monday at `00:00:00`
- A session inserted to straddle a week boundary (e.g. Sunday 23:50 → Monday 00:20) is attributed entirely to the week containing Monday's date when querying with `current_week_bounds()`'s range, not split or counted in the prior week
- Calling `period_hours_and_earnings()` with `current_day_bounds()` for a test user produces the same hours/earnings values `todays_summary()` would have produced for the same stored sessions (regression check — same inputs, same outputs, different code path)

---

## Phase 2: API endpoint

### Overview

Extend `employee.php`'s `GET` response with week/month fields, computed via the new generic function instead of the removed `todays_summary()`.

### Changes Required:

#### 1. Extend employee profile response

**File**: `public/api/employee.php`

**Intent**: Surface week/month hours and earnings on the same resource the employee page already fetches, replacing the "today" computation's old code path with the new one and adding two new sibling windows, following the established flat-field API convention.

**Contract**: The `GET` handler computes `$active = active_session($pdo, $id)` once, computes the three boundary pairs via `current_day_bounds()`/`current_week_bounds()`/`current_month_bounds()`, and calls `period_hours_and_earnings()` three times (passing `$active` into each). The response gains `hours_week`, `earnings_week`, `hours_month`, `earnings_month` alongside the existing `hours_today`, `earnings_today` (now sourced from the new function) and unchanged `clocked_in_since` (still `$active['started_at'] ?? null`, computed directly rather than via the removed function).

### Success Criteria:

#### Automated Verification:

- `php -l` on `employee.php` reports "No syntax errors detected"
- With `php -S localhost:8000 -t public` running and a seeded employee logged in: `GET /api/employee.php?id=<own id>` returns `200` with `hours_week`, `earnings_week`, `hours_month`, `earnings_month` present alongside the existing fields, and `hours_today`/`clocked_in_since` behave identically to before this change (clock-in → non-null `clocked_in_since` and growing `hours_today`; clock-out → `clocked_in_since: null`)

#### Manual Verification:

- `earnings_week` and `earnings_month` equal the sum of each underlying session's own hours times its own historical rate (verified against a test employee with a rate change mid-week), not `hours_week * current_hourly_rate`

---

## Phase 3: Frontend

### Overview

Show week/month hours and earnings on the employee profile page, alongside today's figures.

### Changes Required:

#### 1. Employee profile page

**File**: `public/employee/index.html`, `public/employee/app.js`

**Intent**: Render the two new windows using the exact same formatting conventions already established for "today" (FR-009, FR-011).

**Contract**: `index.html` gains `hours-week`/`earnings-week`/`hours-month`/`earnings-month` elements alongside the existing today fields. `loadProfile()` renders all four with `.toFixed(2)`, the same null-guard pattern already used for `earnings_today`.

### Success Criteria:

#### Manual Verification:

- Logging in as an employee shows today's, this week's, and this month's hours and earnings together
- Clocking in and out updates all three windows' hours/earnings consistently (today, week, and month all increase by the same session's contribution)
- A rate change mid-week/month (admin updates the employee's rate), followed by a reload, shows the week/month earnings correctly blending the old and new rate across the relevant sessions — not retroactively repricing the whole period at one rate
- Usable at a ~375px-wide mobile viewport, consistent with the existing page's responsive styling

---

## Testing Strategy

### Unit Tests:

No test runner exists in this stack — `period_hours_and_earnings()` and the boundary helpers are verified manually against a seeded test user with a deliberate rate change (Phase 1 Manual Verification), same approach as `todays_summary()` was in `work-session-tracking`.

### Integration Tests:

The `curl`-against-`php -S` sequence in Phase 2's Automated Verification is the closest equivalent to an integration test available without adding tooling.

### Manual Testing Steps:

1. Seed a test employee with an old rate, then a newer rate a few days later (`effective_from` apart), and sessions on both sides of that boundary.
2. Query week/month totals and confirm earnings correctly blend both rates rather than applying one rate to the whole period.
3. Insert a session straddling a week boundary (Sunday night → Monday morning) and confirm it lands entirely in the week containing Monday, not split or in the prior week.
4. Log in as an employee, clock in and out, and confirm today/week/month hours and earnings all update consistently.
5. Reload the employee page after an admin-side rate change and confirm week/month figures reflect the historically-correct blend, not a flat current-rate recompute.

## Performance Considerations

Not a concern at this scale (`target_scale.users: small`, `qps: low`) — each `period_hours_and_earnings()` call scans a handful of rows per user per window; the correlated subquery runs once per matching session row, still a small number at this scale. No caching or query optimization needed beyond the existing `idx_user_started`/`idx_user_ended` indexes.

## Migration Notes

None — no schema changes. This plan only adds read logic over `work_sessions` and `employee_rates`, both already fully populated by prior changes.

## References

- Roadmap: `context/foundation/roadmap.md` (S-02)
- Research: `context/changes/employee-week-month-totals/research.md`
- PRD: `context/foundation/prd.md` (FR-009, FR-011)
- Prior implementation: `context/archive/2026-12-02-work-session-tracking/plan.md`

## Progress

> Convention: `- [ ]` pending, `- [x]` done. Append ` — <commit sha>` when a step lands. Do not rename step titles.

### Phase 1: Shared PHP helper

#### Automated

- [x] 1.1 `php -l` passes on src/sessions.php — 9970c1f

#### Manual

- [x] 1.2 Per-session historical rate blending verified against a test employee with a mid-period rate change — 9970c1f
- [x] 1.3 `current_week_bounds()` returns the correct Monday-start range for a known date — 9970c1f
- [x] 1.4 A week-boundary-straddling session attributes entirely to the week containing Monday's date — 9970c1f
- [x] 1.5 period_hours_and_earnings() with current_day_bounds() matches todays_summary()'s old output for the same data (regression check) — 9970c1f

### Phase 2: API endpoint

#### Automated

- [x] 2.1 `php -l` passes on employee.php — b39f328
- [x] 2.2 curl sequence confirms hours_week/earnings_week/hours_month/earnings_month present and hours_today/clocked_in_since behave identically to before — b39f328

#### Manual

- [x] 2.3 earnings_week and earnings_month correctly blend per-session historical rates, not hours * current_hourly_rate — b39f328

### Phase 3: Frontend

#### Manual

- [x] 3.1 Today, week, and month hours/earnings all shown together — d273d8d
- [x] 3.2 Clocking in/out updates all three windows consistently — d273d8d
- [x] 3.3 A mid-period rate change is reflected correctly in week/month earnings after reload — d273d8d
- [x] 3.4 Usable at ~375px viewport width — d273d8d
