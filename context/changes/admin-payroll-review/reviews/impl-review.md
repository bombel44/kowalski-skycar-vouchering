<!-- IMPL-REVIEW-REPORT -->
# Implementation Review: Admin Payroll Review Implementation Plan

- **Plan**: context/changes/admin-payroll-review/plan.md
- **Scope**: Full plan
- **Reviewed phases**: 1, 2, 3
- **Date**: 2026-12-02
- **Verdict**: APPROVED
- **Findings**: 0 critical, 0 warnings, 4 observations

## Verdicts

| Dimension | Verdict |
|-----------|---------|
| Plan Adherence | PASS |
| Scope Discipline | PASS |
| Safety & Quality | PASS |
| Architecture | PASS |
| Pattern Consistency | PASS |
| Success Criteria | PASS |

## Summary

All 7 planned changes across 3 phases verified as MATCH against the actual code — no drift, no missing items, no unplanned scope creep. The one deviation from the plan's literal text (editing `public/admin/app.js` in addition to `public/admin/index.html` for the Payroll link) is the minimal necessary companion to adding a button element and stays within the "one link/button in the topbar" contract — not scope creep.

All `php -l` checks re-verified clean. No security findings (SQL fully parameterized, `require_role('admin')` present and correctly ordered on both new endpoints, no XSS vectors — all DOM construction uses `createElement`/`textContent`, never `innerHTML` with dynamic data). No data-safety issues (this phase is read-only). The subtle F1-class bug (PHP `strtotime()` on a raw MySQL-local DATETIME string) that was fixed in a prior change is correctly avoided in the new `daily_hours_and_earnings()` — it sources the active session's elapsed time from `UNIX_TIMESTAMP(started_at)` via `active_session()`, never re-deriving it with `strtotime()`.

Four OBSERVATION-level findings below — none block merge; all are either explicitly accepted tradeoffs or minor, low-risk duplication not worth addressing at the current call-site count.

## Findings

### F1 — Per-employee N+1 query loop in the overview endpoint (accepted by design)

- **Severity**: OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Safety & Quality
- **Location**: public/api/payroll-overview.php:20-39
- **Detail**: The overview loops every employee, calling `current_rate()` + `active_session()` + `employee_summary()` (which itself issues 3 queries) per row. This is a textbook N+1 pattern, but the plan's "Performance Considerations" section explicitly measured and accepted this tradeoff at the app's declared scale (`target_scale: users: small, qps: low`), after testing a batched single-query alternative and finding it degrades to a full table scan with no measurable benefit at this data volume.
- **Fix**: None needed — already a documented, deliberate decision in the plan.
- **Decision**: SKIPPED — plan already justified this tradeoff.

### F2 — Response-assembly sequence duplicated across employee.php and payroll-overview.php

- **Severity**: OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Pattern Consistency
- **Location**: public/api/employee.php:33-36, public/api/payroll-overview.php:21-24
- **Detail**: Both endpoints inline the same `current_rate()` → `active_session()` → `employee_summary()` → assemble-response sequence. The project's own stated convention (`src/sessions.php`'s header comment: "business logic business logic... kept here so endpoint files stay thin dispatch scripts") would suggest factoring this into one helper, but with only two call sites the duplication is mild and not incorrect.
- **Fix**: Optional — consider extracting an `employee_profile()`-style helper into `src/sessions.php` if a third caller appears; not worth doing for two call sites today.
- **Decision**: FIXED — extracted `employee_payroll_data(PDO $pdo, int $userId): array` in `src/sessions.php` (wraps `current_rate()` + `active_session()` + `employee_summary()`); `public/api/employee.php` and `public/api/payroll-overview.php` now call it instead of duplicating the sequence.

### F3 — Rate correlated-subquery duplicated verbatim across two functions

- **Severity**: OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Pattern Consistency
- **Location**: src/sessions.php:71-73 (period_hours_and_earnings), src/sessions.php:146-148 (daily_hours_and_earnings)
- **Detail**: The identical `SELECT er.hourly_rate FROM employee_rates er WHERE ... ORDER BY effective_from DESC LIMIT 1` correlated subquery string appears twice, verbatim. Not a correctness issue today, but a future change to the rate-lookup rule would need to be made in both places.
- **Fix**: Optional — low risk at current size; no action needed now.
- **Decision**: FIXED — extracted the fragment into a module-level `RATE_AT_SESSION_END_SQL` constant in `src/sessions.php`, interpolated into both queries. Verified live against the dev DB (rolled back) that both functions still return correct hours/earnings.

### F4 — Unenforced invariant comment in daily_hours_and_earnings

- **Severity**: OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Safety & Quality
- **Location**: src/sessions.php:171-174
- **Detail**: The comment states `$start`/`$end` are "PHP-local window-boundary strings produced by `current_month_bounds()`" — true for the only current caller (`payroll-log.php`), but the function signature accepts any `string $start, string $end` and nothing enforces this invariant for a future caller that might pass MySQL-round-tripped bounds instead.
- **Fix**: None needed now — single call site today; revisit if a second caller with different bounds-sourcing appears.
- **Decision**: FIXED (stronger than originally proposed) — replaced the `strtotime($start)`/`strtotime($end)` timestamp comparison with a direct `Y-m-d` date-prefix comparison (`$todayKey >= substr($start, 0, 10) && $todayKey < substr($end, 0, 10)`), eliminating the invariant dependency entirely rather than just documenting it. Re-verified live against the dev DB (rolled back): mid-month rate blending, zero-session, and active-session-today synthesis all still correct.
