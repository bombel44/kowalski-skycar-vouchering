# Testing: Aggregation & Session Integrity — Plan Brief

> Full plan: `context/changes/testing-aggregation-session-integrity/plan.md`
> Research: `context/changes/testing-aggregation-session-integrity/research.md`

## What & Why

Bootstrap this project's first automated test harness and use it to prove
the two highest-impact, currently zero-coverage risks named in
`context/foundation/test-plan.md`: the day/week/month hours/earnings
aggregation math, and the single-active-session Start/Stop guard. Both have
only ever been verified by hand (curl sequences) in the archived plans that
shipped them.

## Starting Point

All the logic under test already lives in `src/sessions.php` as plain PDO
functions (no framework, no classes) — `period_hours_and_earnings()`,
`employee_summary()`, `daily_hours_and_earnings()`, `start_session()`,
`stop_session()`, `active_session()`. No test tooling exists yet. A real
MySQL 8.0 instance with the full schema (and live dev data) is already
running locally.

## Desired End State

A single command, `php tests/run.php`, runs 15 integration test cases
against the real local database and exits non-zero on any failure — safe to
run repeatedly against the shared dev database because every test rolls
back its own transaction.

## Key Decisions Made

| Decision | Choice | Why (1 sentence) | Source |
| --- | --- | --- | --- |
| Test DB isolation | Per-test transaction, rolled back | Zero setup friction — works immediately against the existing schema/user, no privilege change or sudo step needed. | Plan (user-confirmed) |
| Risk #2 concurrency scope | Sequential-only (no true concurrent-race test) | The race is pre-existing, documented, accepted MVP debt (PRD Open Question 2) — simulating real concurrency is real effort spent proving a gap the team already chose not to fix. | Plan (user-confirmed) |
| Test runner | Dependency-free custom PHP runner, not PHPUnit | PHPUnit 9/10/11 all require the `dom`/`mbstring`/`xmlwriter` PHP extensions, none of which are installed here, and installing them needs `sudo` (unavailable in this session). test-plan.md already names a lightweight custom runner as an accepted equivalent. | Plan (discovered mid-planning) |
| `daily_hours_and_earnings()` scope | Included in Phase 2 | It's a separate implementation of the same risk class (duplicated top-up logic, different comparison style) sharing the same fixtures — cheap to cover once the harness exists. | Plan |

## Scope

**In scope:**
- A dependency-free test runner (`tests/run.php`, `tests/support.php`) with per-test transaction isolation and fixture helpers
- 7 hand-computed aggregation test cases (per-session historical rate, week/month boundary shape and half-open-interval edge, in-progress top-up, per-day breakdown)
- 7 session-integrity test cases (Start/Stop lifecycle, sequential double-Start rejection, per-user scoping, double-Stop no-op)

**Out of scope:**
- True concurrent-request testing for Risk #2
- Any product fix for the Risk #2 race (PRD Open Question 2 stays open)
- Risk #3 (timezone/boundary), #5 (retroactive rate), #6 (zero-session display) — later rollout phases
- HTTP-level/endpoint tests — rollout Phase 3
- CI wiring — rollout Phase 4
- Installing PHP extensions or retrying PHPUnit

## Architecture / Approach

Three phases, each building on the last: (1) the runner + isolation +
fixtures, proven safe with one smoke test before anything else depends on
it; (2) aggregation math cases; (3) session-integrity cases. All tests call
`src/sessions.php` functions directly against a real transaction-wrapped
`PDO` — no HTTP layer involved.

## Phases at a Glance

| Phase | What it delivers | Key risk |
| --- | --- | --- |
| 1. Test harness bootstrap | Runner + fixtures + transaction isolation, proven via smoke test | Isolation must actually prevent corrupting live dev data |
| 2. Aggregation math tests | 7 cases locking in Risk #1 | Oracle problem — must hand-compute, not assert against the query's own output |
| 3. Session integrity tests | 7 cases locking in Risk #2 | Must test the *documented* contract, not silently fix the known race |

**Prerequisites:** A local `config.php` pointing at a reachable MySQL instance with migrations 0001–0004 applied (already true in this environment).
**Estimated effort:** ~1 session across 3 phases — no production code changes, test-only additions.

## Open Risks & Assumptions

- A real PHP(UTC)/MySQL(CET) timezone mismatch was found during research and is reproducible today — it's Risk #3's concern (a later rollout phase), but Phase 2's boundary test cases deliberately avoid depending on wall-clock midnight timing to stay out of that scope.
- Production (home.pl shared hosting) may have a similarly restricted PHP extension set to local dev — unverified, but irrelevant here since this suite only runs locally/in CI, never in production.

## Success Criteria (Summary)

- `php tests/run.php` reports `15/15 passed`
- `users`/`employee_rates`/`work_sessions` row counts are identical before and after any run of the suite
- Re-running the suite twice in a row produces identical results
