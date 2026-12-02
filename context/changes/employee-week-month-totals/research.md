---
date: 2026-12-02T03:13:24+01:00
researcher: Claude (10x-research)
git_commit: 6671cbf517d215c9035d042057264c15f740a047
branch: main
repository: kowalski-skycar-vouchering
topic: "Groundwork for roadmap slice S-02 (employee-week-month-totals)"
tags: [research, codebase, sessions, rates, roadmap-s-02]
status: complete
last_updated: 2026-12-02
last_updated_by: Claude (10x-research)
---

# Research: Groundwork for employee week/month hours & earnings view (roadmap S-02)

**Date**: 2026-12-02T03:13:24+01:00
**Researcher**: Claude (10x-research)
**Git Commit**: 6671cbf517d215c9035d042057264c15f740a047
**Branch**: main
**Repository**: kowalski-skycar-vouchering

## Research Question

What groundwork — existing patterns, prior decisions, open questions, and implementation surface — does the employee-week-month-totals change (roadmap slice S-02: "Employee sees their own hours and earnings totals for the current week and month") need before it can be planned?

## Summary

S-02 extends the already-implemented "today" computation in `src/sessions.php:57-83` (`todays_summary()`, from the `work-session-tracking` change) to week and month windows. No new database table or migration is needed — `work_sessions` already stores every session's `started_at`/`ended_at`, and week/month totals are pure aggregation over that existing data (`src/sessions.php:60-62`).

Two genuinely open product decisions block a clean plan, both already flagged but not yet resolved:

1. **Week-start day** — Monday vs. Sunday. Flagged as an explicit Unknown in `context/foundation/roadmap.md:100` with `Block: no` (a default is assumable), but no decision has been recorded anywhere in the PRD, shape-notes, or archived plans.
2. **Historical-rate correctness for week/month earnings** (not previously flagged anywhere — a new finding from this research, detailed below) — whether week/month earnings should apply the hourly rate that was active *when each session happened*, or simply multiply the whole period's hours by the *current* rate the way `todays_summary()` does for "today." This has no real consequence at a one-day window but becomes materially different at week/month windows if an admin changes a rate mid-period, and it sits directly on the PRD's own correctness guardrail.

Everything else needed — the day-attribution precedent to generalize, the existing API response shape to extend, and the UI pattern to follow — is already established and consistent, with no blocking unknowns.

## Detailed Findings

### The "today" pattern this change extends

`src/sessions.php:57-83` (`todays_summary()`) is the direct precedent S-02 generalizes:

- `hours_today` sums closed sessions via `SUM(TIMESTAMPDIFF(SECOND, started_at, ended_at))/3600.0` filtered on `DATE(ended_at) = CURDATE()` (`src/sessions.php:59-62`) — note the filter is on **`ended_at`'s** date, not `started_at`'s. This is the "attribute to the Stop day" rule from the `work-session-tracking` plan's Critical Implementation Details (`context/changes/work-session-tracking/plan.md:39`, now implemented).
- A currently-active session's elapsed time (`started_at` to now) is added provisionally on top, computed in PHP (`src/sessions.php:73`, `(time() - strtotime($active['started_at'])) / 3600.0` — changed from an earlier `TIMESTAMPDIFF` SQL round-trip during this change's impl-review).
- `earnings_today` is `hours_today * $hourlyRate`, where `$hourlyRate` is passed in by the caller as a single scalar (`src/sessions.php:76`).

`public/api/employee.php:33-34` is the caller: it computes `current_rate($pdo, $user['id'])` once and passes that single rate into `todays_summary()`. The `GET` response (`public/api/employee.php:36-45`) is a flat object: `id, username, role, active, current_hourly_rate, hours_today, earnings_today, clocked_in_since`.

`public/employee/app.js:19-41` (`loadProfile()`) is the rendering precedent: it fetches that same `GET /api/employee.php?id=...` response, formats `hours_today`/`earnings_today` with `.toFixed(2)`, and formats `clocked_in_since` to `HH:MM` via `.slice(11, 16)` on the raw `DATETIME` string.

### Open question #1 (already flagged): week-start day

`context/foundation/roadmap.md:100` records this as S-02's one Unknown: *"What day does the 'week' start on for weekly aggregation (e.g. Monday vs. Sunday)? — Owner: user. Block: no (a reasonable default — ISO week, Monday start — can be assumed and corrected before this ships)."* No PRD, shape-notes, or archived-plan text resolves this any further — searched for `week.?start|iso.?week|week.?boundary|month.?boundary` across all of `context/` and the only hits are this roadmap line and its accompanying Risk note (`context/foundation/roadmap.md:101`). This is a real, still-open decision for `/10x-plan`'s interview, not something this research can settle.

"Month" has no equivalent open question anywhere — calendar month (1st to last day of the current month) is the only reading anyone has written down, so it's a safe default rather than an open question, but it's still worth a plan-time confirmation since it's an otherwise-undefined term.

### Open question #2 (new finding): which hourly rate applies to week/month earnings?

This is the most consequential finding of this research. The rate-history design makes it a real fork, not a style question:

- `employee_rates` is an **insert-only history table** (`context/archive/2026-12-01-auth-and-users/migrations/0002_create_employee_rates.sql` equivalent; schema recapped in `context/archive/2026-12-01-auth-and-users/plan.md:79-88`). Every rate change is a new row with its own `effective_from`; nothing is ever overwritten.
- The only read function that exists is `current_rate(PDO $pdo, int $userId): ?float` (`src/auth.php:66-79`), which returns the single rate effective **as of `NOW()`** — `effective_from <= NOW() ORDER BY effective_from DESC LIMIT 1`. There is no `rate_as_of($date)` or per-session rate lookup anywhere in the codebase.
- `todays_summary()`'s single-scalar-rate design (`src/sessions.php:57,76`) means it implicitly assumes the rate hasn't changed within the window being summed. For a **one-day** window this is a reasonable simplification (a same-day rate change is an edge case nobody has raised). For a **week or month** window it is a materially different assumption: if an admin changes an employee's rate partway through the week/month, naively reusing `current_rate()` across the whole period would apply the *new* rate retroactively to hours worked under the *old* rate (or vice versa, depending on which rate is "current" at render time).
- The PRD's own Non-Goals text cuts both ways and does not resolve this cleanly: `context/archive/2026-12-01-auth-and-users/plan.md:26` states "the rate history table exists so the *current* rate is always correct, but only the current rate is ever exposed; historical rates are stored, not surfaced" — read one way, this licenses the simple "just use `current_rate()`" approach for week/month too. But the PRD's correctness guardrail (`context/foundation/prd.md` § Success Criteria → Guardrails, also in `context/foundation/shape-notes.md:70`) states "Hours and earnings calculations must be correct — incorrect payroll numbers are worse than not having the app at all," which cuts the other way: a week/month figure that silently misattributes which rate applied to which hours is exactly the kind of "incorrect payroll number" that guardrail exists to prevent.
- Both readings are defensible from the artifacts alone; this is a genuine product decision, not an implementation detail, and belongs in `/10x-plan`'s interview for this change rather than being decided here.

### Implementation surface (no architectural surprises)

- **No new migration.** `work_sessions` (`migrations/0004_create_work_sessions.sql`) already has everything a week/month query needs (`user_id`, `started_at`, `ended_at`), plus indexes on both (`idx_user_started`, `idx_user_ended`) that a week/month `WHERE ended_at BETWEEN ? AND ?`-style query would use directly.
- **`src/sessions.php` grows**, most likely with new functions mirroring `todays_summary()`'s shape (e.g. a `this_week_summary()`/`this_month_summary()` pair, or a single date-range-parameterized function reused for all three windows) — which shape is better is a design decision for `/10x-plan`, not predetermined by anything in the codebase today.
- **`public/api/employee.php`'s `GET` response grows** with more fields, following the same flat-field precedent `hours_today`/`earnings_today` already established (`public/api/employee.php:42-43`) rather than introducing a nested shape — no code forces this, but it's the path of least resistance given the existing convention.
- **`public/employee/app.js`/`index.html` grow** with more display elements, following the exact rendering/formatting conventions already in `loadProfile()` (`.toFixed(2)` for figures, no live-ticking timer, re-render-on-fetch).
- **Admin-side consumption**: `context/foundation/roadmap.md`'s S-03 (`admin-payroll-review`) explicitly lists `Prerequisites: S-01, S-02` — meaning whatever week/month computation S-02 builds is expected to be reused by S-03 for the cross-employee admin view (`context/foundation/roadmap.md:47,113`). Whatever function shape S-02 settles on should be written with that second caller in mind (e.g. accept a `$userId` parameter cleanly, as `todays_summary()` already does) rather than being employee-profile-specific.

## Code References

- `src/sessions.php:57-83` — `todays_summary()`, the pattern to generalize.
- `src/sessions.php:6-19` — `active_session()`, reusable as-is for week/month's "currently clocked in" figure.
- `src/auth.php:66-79` — `current_rate()`, the only existing rate-lookup function (current-rate-only, no historical variant).
- `public/api/employee.php:33-45` — the GET handler wiring `current_rate()` + `todays_summary()` into the response; the extension point for week/month fields.
- `public/employee/app.js:19-41` — `loadProfile()`, the rendering precedent (formatting, button-state toggling, no polling).
- `migrations/0004_create_work_sessions.sql` — the table week/month queries will aggregate over; no new migration needed.
- `migrations/0002_create_employee_rates.sql` (recapped in `context/archive/2026-12-01-auth-and-users/plan.md:79-88`) — the insert-only rate-history table that makes the historical-rate question (above) a real fork rather than a non-issue.

## Architecture Insights

- This codebase's consistent pattern for "business logic that spans a time window" is: a single PHP function in `src/*.php` takes `PDO $pdo, int $userId` (plus whatever scalar inputs it needs), does the date-math in SQL where possible (`TIMESTAMPDIFF`, `DATE(...) = CURDATE()`), and returns a plain associative array — never an object, never a class. S-02 should follow this exactly; introducing a class or a different return shape here would be the first break from an otherwise uniform convention across `src/auth.php` and `src/sessions.php`.
- Rate application is currently always a single scalar multiply (`hours * rate`), never a per-session or per-interval rate lookup. This is the crux of the open historical-rate question above — building per-session rate attribution would be the first time this codebase computes earnings any other way.
- API responses for this resource (`employee.php`) are flat, not nested, and additive — every change so far (`current_hourly_rate` in `auth-and-users`, then `hours_today`/`earnings_today`/`clocked_in_since` in `work-session-tracking`) has added sibling fields to the same object rather than introducing a sub-object. Breaking that convention for week/month (e.g. a nested `{week: {...}, month: {...}}`) would be a deliberate, visible departure worth calling out explicitly in a plan if chosen.

## Historical Context (from prior changes)

- `context/archive/2026-12-01-auth-and-users/plan.md:26` — explicit statement that historical rates are "stored, not surfaced," the strongest textual signal toward the simple current-rate-only reading of the open historical-rate question above.
- `context/archive/2026-12-01-auth-and-users/plan.md:42` — the `effective_from <= NOW()` anchoring idiom that `todays_summary()`'s day-attribution logic (and any week/month equivalent) directly mirrors.
- `context/changes/work-session-tracking/plan.md:39` (Critical Implementation Details) — the "attribute to the Stop day" rule this research treats as the precedent to generalize to week/month boundaries.
- `context/changes/work-session-tracking/reviews/impl-review.md` — the just-completed review of the "today" implementation; its two fixed findings (HH:MM formatting, `.toFixed(2)` rounding) are exactly the kind of frontend-rendering detail S-02 should replicate correctly the first time rather than repeat-and-fix.

## Related Research

- None exists yet for this change; this is the first research artifact under `context/changes/employee-week-month-totals/`.

## Open Questions

1. **Week-start day** (Monday vs. Sunday) — already flagged in `context/foundation/roadmap.md:100`, still unresolved. Needs a `/10x-plan` interview answer.
2. **Which hourly rate applies to week/month earnings when a rate changed mid-period** — new finding from this research, not previously flagged anywhere. Needs a `/10x-plan` interview answer; the PRD's artifacts support either reading (see Detailed Findings above) and this research deliberately does not pick one.
3. **Function/response shape for week+month** (one combined function vs. two; flat vs. nested API fields) — not a blocking unknown, but worth a deliberate choice in `/10x-plan` given S-03's stated dependency on reusing whatever S-02 builds.
