---
date: 2026-12-02T03:13:52Z
researcher: Claude (claude-sonnet-5)
git_commit: ab5620e81e1fd1715079f0b05f0d53a1b6e2340e
branch: main
repository: kowalski-skycar-vouchering
topic: "Admin payroll review (S-03): what exists, what's missing, and how to shape the design"
tags: [research, codebase, admin, payroll, sessions, aggregation, schema]
status: complete
last_updated: 2026-12-02
last_updated_by: Claude (claude-sonnet-5)
---

# Research: Admin payroll review (S-03)

**Date**: 2026-12-02T03:13:52Z
**Researcher**: Claude (claude-sonnet-5)
**Git Commit**: ab5620e81e1fd1715079f0b05f0d53a1b6e2340e
**Branch**: main
**Repository**: kowalski-skycar-vouchering

## Research Question

Roadmap slice S-03 (`admin-payroll-review`, PRD refs US-02/FR-003/FR-004/FR-005) needs an implementation plan. Before planning: what already exists in the codebase that this change can reuse, what's genuinely missing, what prior decisions/constraints from the PRD/roadmap/archived changes bear on it, and what's the right query/aggregation shape for (a) one employee's day-by-day log and (b) all-employees daily/weekly/monthly totals?

## Summary

Nothing admin-payroll-specific exists yet — no day-by-day grouping query, no cross-employee aggregation, no payroll UI, and no navigation between admin pages (`src/sessions.php` full read; grep for `GROUP BY DATE`/`daily`/`payroll`/`worklog` across `src/`, `public/`, `migrations/` returned zero matches). What does exist is a solid, reusable foundation: `period_hours_and_earnings()` (`src/sessions.php:58-109`) already implements the exact per-session historical-rate correlated-subquery pattern this change needs, just scoped to one user and one window. The PRD draws a real, deliberate line between FR-003 (one selected employee's **daily log**, i.e. a day-by-day breakdown) and FR-004/FR-005 (all-employees **totals** per day/week/month) — these are two different views with two different query shapes, not one feature with one query. Both shapes were tested live against the real dev MySQL instance and work cleanly under `ONLY_FULL_GROUP_BY`. The plan should treat "N queries looped in PHP across 5 employees" as acceptable at this app's declared scale (`target_scale: users: small, qps: low`, prd.md:8-11) rather than building a single monster cross-employee query — the single-query alternative was also tested and works, but degrades to a full table scan with no employee-count benefit at this data volume, so it's not a clear win. One real ambiguity surfaced that the plan must resolve explicitly, not silently: the PRD's acceptance-criteria wording "reflecting each employee's **currently assigned** hourly rate" (prd.md:63-66) could be read as "use `current_rate()`," but that would contradict the already-resolved forward-only-rate-history decision and the S-02 precedent of per-session historical rates — the research recommends keeping the historical-rate pattern and flagging the wording as a documentation ambiguity, not a design change.

## Detailed Findings

### Existing reusable backend layer

- `src/sessions.php:58-109` — `period_hours_and_earnings(PDO $pdo, int $userId, ?float $currentHourlyRate, string $start, string $end, ?array $activeSession): array` returns one `['hours' => float, 'earnings' => ?float]` pair for one user over one `[start, end)` window. Earnings use a correlated subquery per closed session picking the `employee_rates` row with `effective_from <= ws.ended_at` (lines 70-73) — not a single scalar current-rate multiply. An active (unclosed) session's elapsed time is added uniformly if "now" falls in the window (lines 86-102), using `UNIX_TIMESTAMP(started_at)` sourced from MySQL rather than PHP's `strtotime()` (the F1 fix from the prior change's impl-review, commit `8be5791`).
- `src/sessions.php:111-134` — `current_day_bounds()`, `current_week_bounds()` (Monday-start ISO week), `current_month_bounds()`, each returning `[string $start, string $end]`.
- `src/auth.php:66-79` — `current_rate(PDO $pdo, int $userId): ?float`, the single-scalar "rate right now" lookup. This is a *different* idiom from the per-session historical lookup inside `period_hours_and_earnings()` — see the Open Questions / ambiguity note below.
- `src/session.php:23-43` — `require_login()`/`require_role(string $role)` are the existing authz guards; `require_role('admin')` is the established pattern for admin-only endpoints (used in `public/api/employees.php:13,32`).
- `src/http.php:5-11` — `json_response(array $data, int $status = 200)` is the uniform response helper; all new endpoints should use it, matching every existing endpoint.

### Existing admin-side API and UI (what's there, what's missing)

- `public/api/employees.php:12-28` — `GET` (admin-only) returns `[{id, username, active, current_hourly_rate}, ...]` for every employee with `role = 'employee'`. **No hours/earnings fields at all.**
- `public/api/employee.php:29-56` — `GET` (admin OR the employee themself) returns one employee's `hours_today/week/month` + `earnings_today/week/month` by calling `period_hours_and_earnings()` three times. This endpoint already supports an admin fetching one employee's totals (the authz check at line ~21-22 allows `role === 'admin'` to read any `id`), but it still returns only aggregate totals per window — no day-by-day breakdown, which is what FR-003 needs.
- `public/admin/index.html:1-52` + `public/admin/app.js:1-152` — the only existing admin page: employee CRUD (create, rename, toggle active, update rate) via `/api/employees.php` and `/api/employee.php` PATCH. Table columns are `Username, Active, Current rate, Actions` (index.html:40-44) — no hours/earnings column, no per-day view, no nav menu to anywhere else.
- `public/js/app.js:1-3` — the only router: `role === 'admin' ? '/admin/' : '/employee/'` on login. There is no intermediate payroll page and no shared nav/header component between admin pages — each page is fully standalone and independently calls `/api/me.php` to re-verify its own access.
- **Confirmed absent** (grep across `src/`, `public/`, `migrations/` for `GROUP BY DATE`, `DATE(`, `daily`, `payroll`, `work-log`, `worklog` — zero matches in all four): any code that groups sessions by day, aggregates across employees, or implements a payroll/work-log view of any kind.

### Schema (confirmed via `migrations/*.sql` and live `SHOW CREATE TABLE`)

- `work_sessions(id, user_id, started_at DATETIME NOT NULL, ended_at DATETIME NULL, created_at)` — `idx_user_started(user_id, started_at)`, `idx_user_ended(user_id, ended_at)`. FK to `users(id)`.
- `employee_rates(id, user_id, hourly_rate DECIMAL(8,2), effective_from DATETIME NOT NULL, created_at)` — `idx_user_effective(user_id, effective_from)`, insert-only history (forward-only rate changes, per the already-resolved PRD Open Question 1). FK to `users(id)`.
- `users(id, username UNIQUE, password_hash, role ENUM('admin','employee'), active, created_at, updated_at)`.
- Current dev data: 5 employee rows (`SELECT COUNT(*) FROM users WHERE role='employee'`), 5 `employee_rates` rows, 0 closed `work_sessions` rows (empty — all prior test sessions were seeded and cleaned up during S-02's verification).

### Query-shape feasibility (tested live against the local dev MySQL; read-only `EXPLAIN`/`SELECT` only)

- MySQL `sql_mode` includes `ONLY_FULL_GROUP_BY`. A day-grouped version of the existing pattern — `GROUP BY DATE(ws.ended_at)` for one `user_id`, with the same per-row correlated-rate subquery — runs cleanly with no `ONLY_FULL_GROUP_BY` violation, because the subquery's outer references (`ws.user_id`, `ws.ended_at`) are functionally dependent on the already-grouped row, not a bare non-aggregated column in the outer SELECT list. `EXPLAIN` shows the outer query uses `idx_user_started` (`type=ref`) and the correlated subquery uses `idx_user_effective` (`type=ref`, small per-row `Using filesort` for the `ORDER BY ... LIMIT 1`) — this is index-covered for FR-003's per-employee case.
- A single cross-employee version of the same query (drop the `user_id = ?` filter, `GROUP BY ws.user_id, DATE(ws.ended_at)`) also runs cleanly and the correlated subquery still resolves correctly per row regardless of the outer grouping shape. However, `EXPLAIN` shows the outer `work_sessions` scan degrades to `type=ALL` (full table scan) because there's no leading `user_id =` equality predicate for `idx_user_ended` to seek on. At current data volume (a handful of rows) this is irrelevant, but it means the "one big query" approach has no proven performance edge over looping per employee at this app's scale — it trades N small, perfectly-indexed queries for one full-table-scan query.
- Looping `period_hours_and_earnings()` in PHP once per employee per window (3 windows × 5 employees = 15 queries on an admin payroll page load today) is not a real performance problem given `target_scale: users: small, qps: low, data_volume: small` (prd.md:8-11) — optimizing this into a single batched query now would be premature given the measured tradeoff above.
- Week/month cross-employee totals (FR-004/005's weekly/monthly figures) are not covered by a single `GROUP BY user_id, DATE(ended_at)` query as-is — that query produces day-level rows; week/month totals would need either a second query per window (reusing `current_week_bounds()`/`current_month_bounds()` as the `[start,end)` filter, same as `period_hours_and_earnings()` already does per-user) or in-PHP re-aggregation of the daily rows. The per-window-per-employee loop naturally produces exactly the day/week/month shape FR-004/005 needs without extra aggregation logic.

## Code References

- `src/sessions.php:58-109` - `period_hours_and_earnings()`, the reusable per-user/per-window hours+earnings primitive this change should build on
- `src/sessions.php:111-134` - day/week/month boundary helpers, directly reusable for FR-004/FR-005's per-window totals
- `src/auth.php:66-79` - `current_rate()`, the single-scalar "rate right now" lookup — do not use this for historical hours/earnings (see Open Questions)
- `src/session.php:23-43` - `require_role('admin')`, the established admin-only authz guard
- `public/api/employees.php:12-28` - existing admin employee-list endpoint; has no hours/earnings fields
- `public/api/employee.php:29-56` - existing per-employee profile endpoint; admin can already fetch any employee's today/week/month totals here, but with no day-by-day breakdown
- `public/admin/index.html:36-48`, `public/admin/app.js:94-104` - existing admin employee table and its data-loading function; the pattern a new payroll table/page would follow
- `public/js/app.js:1-3` - the only existing page router; no nav exists between admin pages today
- `migrations/0004_create_work_sessions.sql`, `migrations/0002_create_employee_rates.sql` - schema and index definitions confirmed against live `SHOW CREATE TABLE`

## Architecture Insights

- The codebase's established idiom for "rate as of a point in time" is a correlated subquery anchored on `effective_from <= <some timestamp>, ORDER BY effective_from DESC LIMIT 1` — first established in `current_rate()` (anchored on `NOW()`), then generalized per-row in `period_hours_and_earnings()` (anchored on `ws.ended_at`). Any new day-grouped or cross-employee query should reuse this exact idiom rather than inventing a different rate-lookup shape.
- Every admin-only endpoint uses `require_role('admin')` from `src/session.php`, and every endpoint response goes through `json_response()`. A new payroll endpoint should follow both conventions to stay consistent with `employees.php`/`employee.php`.
- There is currently no shared navigation/layout component across admin pages — each HTML page is standalone and independently re-verifies its own role via `/api/me.php`. Adding a payroll view will need either a new standalone page (following the existing `/admin/index.html` + `app.js` pattern) with its own role check, or introducing the codebase's first shared nav component — a design decision for the plan, not something precedent already answers.

## Historical Context (from prior changes)

- `context/archive/2026-12-02-employee-week-month-totals/plan.md:23` (Key Discoveries, verbatim): "`context/foundation/roadmap.md`'s S-03 (admin payroll review) lists this change as a prerequisite and is expected to reuse whatever function this plan builds — the `$userId`-parameterized, date-range-generic shape chosen here is deliberately written with that second caller in mind." This confirms `period_hours_and_earnings()` is the intended reuse target, but the plan is silent on *how* S-03 should call it across multiple employees (no stated per-employee-loop vs. batched-query decision) — that call-shape choice is this change's own design decision to make, not inherited.
- `context/archive/2026-12-02-employee-week-month-totals/reviews/impl-review.md` (F1, now FIXED via commit `8be5791`): explicitly notes that `period_hours_and_earnings()`'s blast radius grows with each new caller, since it's "the function S-03 will reuse" — reinforcing that this change inherits an already-fixed function, not an open risk, but any *new* query this plan writes (the day-grouped or cross-employee variants) should double-check it also sources time correctly rather than reintroducing a PHP/MySQL clock-mismatch pattern if it needs "now" for an active-session row.
- `context/foundation/roadmap.md:104-114` (S-03 entry, verbatim Risk line): "This is literally the admin's payroll figure — a bug here produces wrong pay... Sequenced last, after S-01 and S-02 have already proven the per-employee computation, so this slice reuses already-verified math across every employee rather than inventing its own." This is an explicit design instruction: reuse `period_hours_and_earnings()`'s math, don't reimplement the rate-blending logic from scratch for the cross-employee case (consistent with the query-shape testing above, which kept the identical correlated-subquery pattern).
- PRD Non-Goals (prd.md:121-126, verbatim): no payroll approval/lock workflow, no rate-history UI/endpoint beyond the current rate being surfaced, no multi-tenant support. These bound S-03's scope — the plan should not add an "approve payroll" step or a rate-history browser.
- PRD Open Question 2 (double clock-in prevention) remains unresolved and deferred, but every mention of it (`work-session-tracking/plan.md:29,251`, `auth-and-users/research.md:24,63`) scopes it strictly to FR-007/008 (Start/Stop), explicitly separate from admin-side concerns. It is not relevant to this change's design.

## Related Research

- `context/archive/2026-12-02-employee-week-month-totals/research.md` - prior research for the directly-preceding slice that built `period_hours_and_earnings()`
- `context/archive/2026-12-02-work-session-tracking/plan.md` - original `todays_summary()` design this change's reused primitive descends from

## Open Questions

- **FR-003 vs FR-004/005 are two different views, not one feature.** The PRD explicitly revised FR-003 (Socratic resolution, prd.md:74) from "all employees on one screen" to "admin selects an employee first, then views that employee's daily log" — a drill-down, day-by-day view for one employee. FR-004/005 are a separate cross-employee totals overview. The plan should design two query shapes / two UI sections (or two pages), not try to force both into one view.
- **No stated date range for the "daily work log" (FR-003).** The PRD is silent on how far back it should go — unbounded history, current month, current week? This needs a product decision in planning; it's not answerable from existing docs.
- **Ambiguity in "reflecting each employee's currently assigned hourly rate" (US-02 acceptance criteria, prd.md:63-66).** Read literally this could suggest using `current_rate()` (today's scalar rate) for all figures, but that contradicts the already-resolved forward-only rate-history decision and the per-session historical-rate pattern `period_hours_and_earnings()` already implements for S-02. Research recommends keeping the historical-rate pattern for any period that could span a rate change, and treating the PRD wording as imprecise phrasing rather than a design directive to revert to a flat current-rate multiply — but this should be called out explicitly in the plan rather than silently resolved, since it's the PRD's own words.
- **No existing nav/shared-layout component.** Whether a payroll view becomes a new standalone admin page (consistent with existing precedent) or motivates the codebase's first shared nav/header component is an open design choice for the plan, not something existing code or docs settle.
- **Single cross-employee query vs. per-employee loop for FR-004/005** — both are technically viable (tested live); the loop is simpler, reuses `period_hours_and_earnings()` unchanged, and is fine at this app's declared scale, while the single query avoids N round-trips but degrades to a full table scan and still needs separate handling for week/month totals. This is a genuine design choice for the plan to make explicitly, not a question requiring further research.
