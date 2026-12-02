# Testing: Aggregation & Session Integrity Implementation Plan

## Overview

Bootstrap the project's first automated test harness — a dependency-free
custom PHP runner, since PHPUnit cannot run in this environment — and use it
to prove the two highest-impact, currently zero-coverage risks from
`context/foundation/test-plan.md`: the day/week/month hours/earnings
aggregation math (Risk #1) and the single-active-session Start/Stop guard
(Risk #2).

## Current State Analysis

- No test tooling of any kind exists in this repo (confirmed: no
  `composer*`, `phpunit*`, or `*.phar` anywhere; `.gitignore` only
  anticipates one, it isn't present). Both risk areas have been verified
  only manually via curl, per the archived plans that shipped them
  (`context/archive/2026-12-02-work-session-tracking/plan.md:251`,
  `context/archive/2026-12-02-employee-week-month-totals/plan.md:172`).
- All aggregation math and the session guard are plain PDO functions in
  `src/sessions.php` — no framework, no classes — directly callable from a
  test with a real `PDO` connection (`src/sessions.php:1-236`).
- A real MySQL 8.0.46 instance is already running locally with the project's
  full schema applied and live dev data in it (`context/changes/testing-aggregation-session-integrity/research.md`
  "Summary"). The only local DB user (`kowalski`) cannot create a separate
  schema.
- **PHPUnit is not viable in this environment.** Downloading and running
  `phpunit-10.phar` here fails immediately: `PHPUnit requires the "ctype",
  "dom", "filter", "json", "libxml", "mbstring", "tokenizer", "xmlwriter"
  extensions, but the "dom", "mbstring", "xmlwriter" extensions are not
  available.` The matching Ubuntu packages (`php8.3-xml`, `php8.3-mbstring`)
  are not installed, and installing them requires `sudo`, which is not
  available in this session. This holds for PHPUnit 9/10/11 alike, since all
  three require the same extension set.

## Desired End State

A dependency-free PHP test runner (`php tests/run.php`) that:

- Isolates every test in its own DB transaction, rolled back on completion,
  so runs never leave residue in the shared `kowalski_skycar` dev database.
- Proves, with independently hand-computed expected values, that
  `period_hours_and_earnings()` / `employee_summary()` /
  `daily_hours_and_earnings()` correctly price each session against the
  rate in effect at its own `ended_at`, correctly bucket sessions at
  week/month boundaries, and correctly top up an in-progress session's
  elapsed time.
- Proves that `start_session()` rejects a second sequential Start for the
  same user while leaving other users unaffected, and that
  `stop_session()` closes a session and no-ops on a second sequential call.

### Key Discoveries:

- `RATE_AT_SESSION_END_SQL` (`src/sessions.php:9-11`) prices every closed
  session against the rate in effect at that session's own `ended_at`, via
  a correlated subquery — not the employee's current rate. Any test seeding
  more than one `employee_rates` row must compute expected earnings
  per-session, not as `total_hours * current_rate`.
- `current_week_bounds()`/`current_month_bounds()` (`src/sessions.php:220-235`)
  are already-shipped, already-reviewed conventions (Monday-start ISO week,
  calendar month) — this phase locks them in, it does not decide them.
- `start_session()` (`src/sessions.php:29-46`) has no DB-level constraint
  behind its check-then-insert guard — this is deliberate, documented MVP
  debt (`context/archive/2026-12-02-work-session-tracking/plan.md:29,41`),
  not something this phase fixes.
- `create_employee()` and `set_employee_rate()` (`src/auth.php:27-65`) open
  their own internal `$pdo->beginTransaction()`/`commit()`. Calling either
  from inside a test's own wrapping transaction would throw ("There is
  already an active transaction"), since PDO/MySQL don't support nested
  transactions — fixtures must seed via direct `INSERT` instead.
- `daily_hours_and_earnings()` (`src/sessions.php:145-210`) duplicates the
  in-progress-session top-up logic with a different implementation
  (string-prefix date comparison, not range comparison) — it needs its own
  test coverage, it is not a thin wrapper.

## What We're NOT Doing

- A true concurrent-request test for Risk #2 (e.g. parallel processes
  racing `start_session()`). Confirmed with the user: sequential-only
  coverage for this phase: the race is pre-existing, documented, accepted
  MVP debt (PRD Open Question 2), and simulating genuine concurrency adds
  real orchestration complexity for a scenario the team already decided not
  to fix at the DB level.
- Any DB-level constraint, advisory lock, or other product fix for the
  Risk #2 race — that is a product decision (PRD Open Question 2), not a
  testing-phase change.
- Granting broader MySQL privileges or standing up a separate test schema.
  Confirmed with the user: tests isolate via per-test transaction rollback
  against the existing `kowalski_skycar` schema instead.
- Risk #3 (timezone/day-boundary mismatch — a real, reproducible PHP-UTC-
  vs-MySQL-CET offset was found during research, see `research.md` "Open
  Questions"), Risk #5 (retroactive rate), and Risk #6 (zero-session
  employee display) — all explicitly scoped to later rollout phases
  (test-plan.md §3 Phases 2–3).
- HTTP-level tests of `clock-in.php`/`clock-out.php` — this phase calls
  `src/sessions.php` functions directly; HTTP/endpoint-level testing is
  rollout Phase 3's scope (access control).
- Wiring this suite into CI (GitHub Actions) — rollout Phase 4's scope.
- Installing the PHPUnit-required PHP extensions, or re-attempting PHPUnit
  — the custom runner is the chosen path for this phase (see Current State
  Analysis).

## Implementation Approach

Build the harness first (Phase 1), prove it's actually safe against the
shared dev database before writing any risk-specific test, then add the two
risk suites (Phases 2–3) on top of it. Both risk suites call
`src/sessions.php` functions directly against a real transaction-wrapped
`PDO`, seeding fixtures via direct `INSERT` statements (bypassing
`create_employee()`/`set_employee_rate()` for the nested-transaction reason
above).

## Critical Implementation Details

**Nested transactions are not supported.** `create_employee()` and
`set_employee_rate()` (`src/auth.php:27-65`) each open and close their own
transaction. Since every test already runs inside its own transaction
(for isolation), fixture helpers must seed rows with plain `INSERT`
statements, never by calling those two functions.

**In-progress-session assertions need a tolerance, not exact equality.**
The elapsed-time top-up in `period_hours_and_earnings()`/
`daily_hours_and_earnings()` is computed from `time()` at call time
(`src/sessions.php:92,101,181,189`), which will differ by a few
milliseconds from whatever moment the test seeded the session's
`started_at`. Assertions on `hours_today`/`earnings_today` for an
in-progress session must use an epsilon-based comparison (e.g. within 0.01
hours), not `===`.

## Phase 1: Test harness bootstrap

### Overview

Stand up the dependency-free runner, the per-test transaction isolation,
and the fixture helpers every later test needs — then prove with one smoke
test that a seeded row is both visible mid-test and gone after rollback,
before any risk-specific test is written.

### Changes Required:

#### 1. Assertion and fixture support

**File**: `tests/support.php`

**Intent**: Provide the handful of primitives every test file needs —
assertion helpers that throw a descriptive `RuntimeException` on failure,
fixture helpers that seed `users`/`employee_rates`/`work_sessions` via
direct `INSERT` (per the Critical Implementation Details nested-transaction
note), and the per-test transaction wrapper that runs one test closure and
reports its outcome.

**Contract**: Plain functions (no classes, matching the rest of the
codebase's style):
- `assert_true(bool $condition, string $message): void`
- `assert_same(mixed $expected, mixed $actual, string $message): void` (strict `===`)
- `assert_float_within(float $expected, float $actual, float $epsilon, string $message): void`
- `seed_employee(PDO $pdo, string $usernamePrefix = 'test'): int` — inserts a uniquely-named (`$usernamePrefix . '_' . uniqid()`) `role = 'employee'` user, returns its id
- `seed_rate(PDO $pdo, int $userId, float $hourlyRate, string $effectiveFrom): void`
- `seed_closed_session(PDO $pdo, int $userId, string $startedAt, string $endedAt): void`
- `seed_open_session(PDO $pdo, int $userId, string $startedAt): void`
- `run_test(string $name, callable $fn): bool` — calls `get_pdo()->beginTransaction()`, invokes `$fn(get_pdo())`, catches `Throwable`, always rolls back (guarded by `inTransaction()`), prints a `PASS`/`FAIL` line (with the throwable's message on failure), returns whether it passed

#### 2. Test runner entry point

**File**: `tests/run.php`

**Intent**: The single command to run the whole suite with no autoloader —
require every `src/` file the tests depend on, discover every file under
`tests/Integration/`, run its test cases, and exit non-zero on any failure
so it's usable as an automated gate later.

**Contract**: Requires `src/db.php`, `src/auth.php`, `src/sessions.php`,
`tests/support.php`; globs `tests/Integration/*.php`; each discovered file
`return`s an `array<string, callable(PDO): void>` mapping test name to test
closure; the runner flattens all of them, calls `run_test()` for each,
prints a final `"<passed>/<total> passed"` summary, and exits `1` if any
test failed, `0` otherwise.

#### 3. Harness smoke test

**File**: `tests/Integration/harness-smoke.php`

**Intent**: Prove the isolation guarantee itself — that a row inserted
during a test is visible within that test, and gone from the shared
database once the test (and its transaction) completes — before any
risk-specific test relies on it.

**Contract**: Returns one test case that: records `COUNT(*)` on `users`,
calls `seed_employee()`, asserts the count increased by exactly 1 within
the same transaction, then manually `rollBack()`s and re-queries `COUNT(*)`
to assert it's back to the original value (proving isolation independent
of the runner's own automatic rollback, which runs after this test body
regardless).

### Success Criteria:

#### Automated Verification:

- `php tests/run.php` exits `0` and reports `1/1 passed` with only the
  smoke test present
- `php -l tests/support.php && php -l tests/run.php && php -l tests/Integration/harness-smoke.php` all report no syntax errors

#### Manual Verification:

- Row counts in `users`/`employee_rates`/`work_sessions` (`mysql -u kowalski
  -p kowalski_skycar -e "SELECT COUNT(*) FROM users"` etc., for all three
  tables) are identical before and after running `php tests/run.php`,
  confirming the live dev data seeded earlier in this change (7 users, 6
  rates, 1 session) is untouched

---

## Phase 2: Aggregation math tests (Risk #1)

### Overview

Hand-computed assertions covering per-session historical-rate pricing, the
week/month boundary convention's half-open-interval edge, and the
in-progress-session top-up, across both `period_hours_and_earnings()` /
`employee_summary()` and the separately-implemented
`daily_hours_and_earnings()`.

### Changes Required:

#### 1. Aggregation test suite

**File**: `tests/Integration/aggregation.php`

**Intent**: Lock in the aggregation math with values computed independently
of the query under test, per `test-plan.md`'s Risk Response Guidance for
Risk #1 (avoid the oracle problem — never assert against "whatever the
query currently returns").

**Contract**: Returns an `array<string, callable(PDO): void>` with these
cases:

1. **Single mid-day session, single rate** — one employee, one rate, one
   closed session safely inside today's bounds; `employee_summary()`'s
   `hours_today`/`earnings_today`/`hours_week`/`earnings_week`/
   `hours_month`/`earnings_month` all equal the session's hours and
   `hours * rate`.
2. **Per-session historical rate across a rate change** — two
   `employee_rates` rows (an older one, then a newer one a few days later)
   and one closed session ending before the rate change, one ending after,
   both inside the current month; `period_hours_and_earnings()` over the
   month window equals `hoursA * oldRate + hoursB * newRate` — explicitly
   *not* `(hoursA + hoursB) * newRate`, which is the bug this case exists
   to catch.
3. **Week boundary helper shape** — `current_week_bounds()`'s start falls
   on a Monday (`date('N', strtotime($weekStart)) === '1'`) and its end is
   exactly 7 days after its start.
4. **Month boundary helper shape** — `current_month_bounds()`'s start is
   the 1st of the current month at `00:00:00` and its end is the 1st of
   the next month at `00:00:00`.
5. **Half-open interval at the week boundary** — using the exact
   `$weekStart` value from `current_week_bounds()`, one closed session
   ending exactly at `$weekStart` and one ending one second before it;
   `period_hours_and_earnings()` over `[$weekStart, $weekEnd)` counts only
   the first.
6. **In-progress session top-up** — an open session seeded with
   `started_at` two hours in the past; `employee_summary()` reports
   `hours_today`/`earnings_today` within 0.01 hours of 2.0 /
   `2.0 * rate` (per the Critical Implementation Details tolerance note).
7. **`daily_hours_and_earnings()` per-day breakdown** — two closed sessions
   on two distinct past days within the current month plus one open
   session for today; the returned per-day array has one correctly-dated,
   correctly-valued entry per day, sorted ascending, with today's entry
   reflecting the in-progress top-up.

### Success Criteria:

#### Automated Verification:

- `php tests/run.php` exits `0` and reports all aggregation cases passing
  alongside the Phase 1 smoke test
- `php -l tests/Integration/aggregation.php` reports no syntax errors

#### Manual Verification:

- Row counts in `users`/`employee_rates`/`work_sessions` are unchanged
  before/after running the suite (same check as Phase 1, re-run now that
  more fixtures are seeded per test)

---

## Phase 3: Session integrity tests (Risk #2)

### Overview

Cover the full Start/Stop lifecycle and the documented sequential
double-Start/double-Stop guard behavior, scoped to sequential calls only
per the agreed decision.

### Changes Required:

#### 1. Session integrity test suite

**File**: `tests/Integration/session-integrity.php`

**Intent**: Prove `start_session()`/`stop_session()`/`active_session()`
behave exactly as already documented and accepted (including the known
TOCTOU gap's single-request-guard behavior), not retroactively decide
PRD Open Question 2.

**Contract**: Returns an `array<string, callable(PDO): void>` with these
cases:

1. **No active session initially** — a freshly seeded employee has
   `active_session()` return `null`.
2. **Start creates an open session** — `start_session()` returns a row with
   `ended_at === null`; `active_session()` now returns a row with the same
   `id`.
3. **Second sequential Start for the same user is rejected** —
   `start_session()` called twice in a row for the same user: the second
   call returns `null`, and exactly one row with `ended_at IS NULL` exists
   for that user afterward.
4. **Start for a different user is unaffected** — with user A already
   clocked in, `start_session()` for user B succeeds (returns non-null) —
   the guard is per-user, not global.
5. **Stop closes the active session** — after Start, `stop_session()`
   returns a row with a non-null `ended_at`; `active_session()` now
   returns `null` for that user.
6. **Second sequential Stop is a no-op** — `stop_session()` called twice in
   a row: the second call returns `null` and the session row is unchanged.
7. **A new session can start after the previous one closed** — Start, Stop,
   Start again: the second Start succeeds and returns a different session
   `id` than the first.

### Success Criteria:

#### Automated Verification:

- `php tests/run.php` exits `0` and reports all session-integrity cases
  passing alongside Phases 1–2
- `php -l tests/Integration/session-integrity.php` reports no syntax errors

#### Manual Verification:

- Row counts in `users`/`employee_rates`/`work_sessions` are unchanged
  before/after running the full suite (final confirmation that the whole
  Phase 1–3 suite leaves the shared dev database untouched)

---

## Testing Strategy

### Unit Tests:

Not applicable — the project's existing pattern (confirmed in research) is
integration-first for this risk class: plain PDO functions with no
seams to unit-test in isolation from the database.

### Integration Tests:

The 3 phases above, in full: harness smoke test, 7 aggregation cases, 7
session-integrity cases — 15 test cases total, all run via
`php tests/run.php`.

### Manual Testing Steps:

1. Run `php tests/run.php` and confirm `15/15 passed`.
2. Compare `SELECT COUNT(*) FROM users|employee_rates|work_sessions` on
   `kowalski_skycar` before and after the run — all three counts must be
   identical to what they were before this change (7/6/1 at the time of
   research, but compare against whatever the live count is at
   implementation time).
3. Re-run `php tests/run.php` a second time immediately after — results
   must be identical (proving no state leaked from the first run that
   would change the second run's outcome).

## Performance Considerations

None expected — all tests run against a local MySQL instance over
`127.0.0.1`, and transaction rollback avoids any real commit/replication
cost.

## Migration Notes

No schema or production-code changes in this plan — test-only additions
under `tests/`.

## References

- Research: `context/changes/testing-aggregation-session-integrity/research.md`
- Rollout plan: `context/foundation/test-plan.md` §3 Phase 1
- `src/sessions.php:1-236` — all aggregation math and the session guard
- `src/auth.php:27-77` — `create_employee()`/`set_employee_rate()` (nested-transaction gotcha), `current_rate()`
- `migrations/0002_create_employee_rates.sql`, `migrations/0004_create_work_sessions.sql` — fixture schema
- `context/archive/2026-12-02-work-session-tracking/plan.md:29,41` — Risk #2's accepted TOCTOU precedent
- `context/archive/2026-12-02-employee-week-month-totals/plan.md:57-62` — Risk #1's boundary convention precedent

## Progress

> Convention: `- [ ]` pending, `- [x]` done. Append ` — <commit sha>` when a step lands.

### Phase 1: Test harness bootstrap

#### Automated

- [x] 1.1 `php tests/run.php` exits 0 and reports 1/1 passed with only the smoke test present — 8f96df1
- [x] 1.2 `php -l` reports no syntax errors on `tests/support.php`, `tests/run.php`, `tests/Integration/harness-smoke.php` — 8f96df1

#### Manual

- [x] 1.3 Row counts in `users`/`employee_rates`/`work_sessions` are identical before and after running `php tests/run.php` — 8f96df1

### Phase 2: Aggregation math tests (Risk #1)

#### Automated

- [x] 2.1 `php tests/run.php` exits 0 and reports all aggregation cases passing alongside the Phase 1 smoke test — 1426950
- [x] 2.2 `php -l tests/Integration/aggregation.php` reports no syntax errors — 1426950

#### Manual

- [x] 2.3 Row counts in `users`/`employee_rates`/`work_sessions` are unchanged before/after running the suite — 1426950

### Phase 3: Session integrity tests (Risk #2)

#### Automated

- [x] 3.1 `php tests/run.php` exits 0 and reports all session-integrity cases passing alongside Phases 1–2 — 4235d4e
- [x] 3.2 `php -l tests/Integration/session-integrity.php` reports no syntax errors — 4235d4e

#### Manual

- [x] 3.3 Row counts in `users`/`employee_rates`/`work_sessions` are unchanged before/after running the full suite — 4235d4e
