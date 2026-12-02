<!-- IMPL-REVIEW-REPORT -->
# Implementation Review: Employee Week/Month Hours & Earnings Implementation Plan

- **Plan**: context/changes/employee-week-month-totals/plan.md
- **Scope**: Full plan
- **Reviewed phases**: 1, 2, 3
- **Date**: 2026-12-02
- **Verdict**: APPROVED
- **Findings**: 0 critical, 1 warning, 0 observations

## Verdicts

| Dimension | Verdict |
|-----------|---------|
| Plan Adherence | PASS |
| Scope Discipline | PASS |
| Safety & Quality | WARNING |
| Architecture | PASS |
| Pattern Consistency | PASS |
| Success Criteria | PASS |

## Findings

### F1 — Active-session elapsed time depends on PHP/MySQL clock-and-timezone agreement

- **Severity**: ⚠️ WARNING
- **Impact**: 🔎 MEDIUM — real tradeoff; pause to reason through it
- **Dimension**: Safety & Quality
- **Location**: src/sessions.php:85-98 (`period_hours_and_earnings()`, active-session branch)
- **Detail**:
  The active-session provisional contribution computes elapsed time as
  `time() - strtotime($activeSession['started_at'])`, mixing PHP's
  process clock/timezone with a MySQL-written `started_at` string
  (written via `NOW()` in `start_session()`). This idiom is inherited
  unchanged from the original `todays_summary()` (already shipped in
  `work-session-tracking`, not introduced by this plan) — Phase 1 kept
  it verbatim per the "today behavior must stay observably identical"
  contract, which was the right call for this plan's scope.

  However, it is a **live, confirmed bug** in the local dev
  environment, discovered empirically during this change's own Phase 2
  manual verification: with MySQL's session timezone at CET (UTC+1)
  and PHP's default timezone at UTC, clocking in and immediately
  re-fetching the profile showed `hours_today` *drop* from `2.0` to
  `1.0005...` instead of rising to `~2.0006` — a ~1 hour arithmetic
  error from `strtotime()` misinterpreting the MySQL-local wall-clock
  string as UTC. Since this function is now also the basis for
  `hours_week`/`hours_month` (and is explicitly designed per the plan
  to be reused by the future admin-payroll-review slice, S-03), the
  blast radius of this pre-existing issue has grown: it previously
  mis-stated one number (`hours_today`) and now mis-states three
  (today/week/month) any time an employee is actively clocked in,
  with the error scaling if PHP and MySQL clocks diverge further.
  This is a real payroll-correctness defect, not a cosmetic one — but
  whether it manifests on home.pl's actual hosting depends on whether
  PHP's `date.timezone` and MySQL's session `time_zone` are configured
  to agree there, which this review hasn't verified.

- **Fix A ⭐ Recommended**: Source "now" from the database, not PHP, for the elapsed-time calculation — e.g. `start_session()`/`active_session()` select `UNIX_TIMESTAMP(NOW())` alongside the row once, and `period_hours_and_earnings()` uses that value instead of `time()`.
  - Strength: Eliminates the cross-process timezone dependency entirely — correctness no longer relies on two separately-configured systems (PHP ini, MySQL session var) agreeing, which matters on shared hosting where you may not control both independently.
  - Tradeoff: One extra scalar query per active-session read (negligible at this app's declared scale: `target_scale.users: small`, `qps: low`).
  - Confidence: HIGH — removes the actual root cause rather than papering over a symptom.
  - Blind spot: Haven't checked whether home.pl's MySQL exposes `UNIX_TIMESTAMP()`/`NOW()` consistently across connections (standard MySQL 8 behavior — should be fine).
- **Fix B**: Force both sides to agree explicitly — `date_default_timezone_set('UTC')` in `src/bootstrap.php` and `SET time_zone = '+00:00'` on the PDO connection in `src/db.php`.
  - Strength: Smaller, localized change; keeps the current pure-PHP-arithmetic approach.
  - Tradeoff: Still two independently-configured settings that must be kept in sync by convention — the next person to touch either file can silently reintroduce the bug.
  - Confidence: MEDIUM — fixes today's observed case but not the underlying fragility.
  - Blind spot: Haven't verified home.pl shared hosting permits setting MySQL session `time_zone` (some shared hosts restrict this).
- **Decision**: FIXED (Fix A, commit 8be5791 — `active_session()` now selects `UNIX_TIMESTAMP(started_at)` so MySQL converts its own stored value to a true Unix epoch directly, rather than round-tripping the naive DATETIME string through PHP's `strtotime()`. Re-verified with the same seeded-session regression that caught the bug: `hours_today` now correctly rises from 2.0 to ~2.0006 after a 2-second clock-in instead of dropping to ~1.0005.)

## Notes

- **Plan Adherence**: Confirmed full match across all three phases — `todays_summary()` fully deleted, SQL subquery matches the plan's spec exactly (earnings not COALESCE'd, only hours is), null-rate gating done in PHP per the `$currentHourlyRate !== null` contract, active-session elapsed time unclipped to `$start`, all four new frontend fields use the same `.toFixed(2)`/null-guard convention as `earnings_today`.
- **Scope Discipline**: Only the four planned files (`src/sessions.php`, `public/api/employee.php`, `public/employee/index.html`, `public/employee/app.js`) plus `context/foundation/roadmap.md` (status bookkeeping) and the change's own planning artifacts were touched. No admin-side (S-03) code, no arbitrary-period browsing, no `employee_rates`/`set_employee_rate()` changes — all "What We're NOT Doing" boundaries held.
- **Safety & Quality**: No SQL injection risk (all queries use bound placeholders, including the new correlated subquery). Authorization check in `employee.php` (`$caller['role'] !== 'admin' && $caller['id'] !== $id`) unchanged and not weakened. No schema/migration changes. Single finding above (F1) is the only issue.
- **Architecture**: `period_hours_and_earnings()` correctly generalizes `current_rate()`'s existing "anchor on `effective_from <=` boundary, `ORDER BY ... DESC LIMIT 1`" idiom from `src/auth.php` to a per-row correlated form. `employee.php` stays a thin dispatcher consistent with `clock-in.php`/`clock-out.php`.
- **Success Criteria**: Both automated checks (`php -l` on `src/sessions.php` and `employee.php`) re-run clean during this review. All manual checkboxes have genuine observable evidence — not rubber-stamped: Phase 1/2 were verified via a seeded test employee (mid-period rate change, week-boundary-straddling session) over `php -S` + curl, and Phase 3 was verified with an actual headless-browser (Playwright) session at both desktop and 375px mobile viewports, including a live clock-in/clock-out cycle, with screenshots reviewed.
