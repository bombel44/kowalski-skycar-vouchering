---
date: 2026-12-02T11:44:00+01:00
researcher: bombel (via Claude Code)
git_commit: 4dc44f29aec93c1c3485163c426b790ca529ea29
branch: main
repository: kowalski-skycar-vouchering
topic: "Phase 1 rollout (testing-aggregation-session-integrity): ground the aggregation math (Risk #1) and single-active-session invariant (Risk #2) in actual code, and ground the Composer-free test-runner bootstrap decision"
tags: [research, codebase, sessions, aggregation, work_sessions, employee_rates, testing, phpunit]
status: complete
last_updated: 2026-12-02
last_updated_by: bombel (via Claude Code)
---

# Research: Phase 1 — Critical-path aggregation & session integrity

**Date**: 2026-12-02T11:44:00+01:00
**Researcher**: bombel (via Claude Code)
**Git Commit**: 4dc44f29aec93c1c3485163c426b790ca529ea29
**Branch**: main
**Repository**: kowalski-skycar-vouchering

## Research Question

Per `context/foundation/test-plan.md` §3 Phase 1, this change must bootstrap a
Composer-free PHP test runner and prove two currently zero-coverage risks:

1. **Risk #1** — hours/earnings aggregation at day/week/month boundaries.
2. **Risk #2** — double Start creating overlapping sessions.

This research grounds *where and how* the aggregation math and the
active-session guard are actually implemented, and what's actually available
in this environment to run a Composer-free integration suite against, so
`/10x-plan` can write a plan without re-discovering any of this.

## Summary

- All aggregation math and the active-session guard live in one file,
  `src/sessions.php`, as plain functions taking a `PDO` — no framework, no
  ORM, straightforward to call directly from a test (`src/sessions.php:1-236`).
- Risk #2 is **not** mitigated at the database level. `work_sessions` has no
  unique constraint tying `user_id` to "at most one open row"
  (`migrations/0004_create_work_sessions.sql:5-14`); `start_session()` does a
  plain check-then-insert with no transaction or lock
  (`src/sessions.php:29-46`). This is a known, previously-accepted TOCTOU gap,
  not new: the `work-session-tracking` plan explicitly documented it as
  deferred under PRD Open Question 2, matching the same pattern already
  accepted for username uniqueness in `auth-and-users`
  (`context/archive/2026-12-02-work-session-tracking/plan.md:29,41`). Phase 1
  should write a **sequential** double-Start test (one request confirms a
  second Start is rejected via `start_session()` returning `null`); a true
  concurrent-race test is out of scope per the Risk Response Guidance unless
  the plan deliberately decides to add DB-level protection, which would be a
  product decision beyond "add tests."
- Risk #1's boundary convention is **already decided and implemented**, not
  an open question for this phase: Monday-start ISO week
  (`src/sessions.php:220-227`) and calendar month
  (`src/sessions.php:229-235`), settled during the archived
  `employee-week-month-totals` change
  (`context/archive/2026-12-02-employee-week-month-totals/plan.md:57-62`).
  Earnings are computed per-session against the rate in effect at that
  session's own `ended_at` via a correlated subquery
  (`src/sessions.php:9-11`), not a blanket current-rate multiply — Phase 1's
  hand-computed expected values must account for this when a test seeds more
  than one `employee_rates` row.
- **No test runner, PHPUnit, Composer, or `vendor/` exists anywhere in the
  repo** (confirmed via `find` for `composer*`/`phpunit*`/`*.phar` — no
  hits). `.gitignore` already anticipates this: `/vendor/`, `composer.phar`,
  and `.phpunit.result.cache` are pre-emptively ignored
  (`.gitignore:8-10`).
- **A Composer-free PHPUnit *is* viable in this environment**: PHP CLI is
  8.3.6, and `phar.phpunit.de/phpunit-10.phar` redirects to a downloadable
  `phpunit-10.5.67.phar` (HTTP 302 confirmed live from this environment) —
  compatible with PHP 8.1–8.3. No `pecl`/`pear` present; no offline mirror
  found on this machine, so the plan should decide whether to vendor the
  `.phar` into the repo (gitignore already allows for it) or document a
  one-time local download step.
- **A real, already-migrated MySQL 8.0.46 database is running locally**
  (`mysqld` via systemd, confirmed reachable at `127.0.0.1:3306`) and holds
  the exact schema from `migrations/0001`–`0004` already applied, with
  live dev data (7 users, 6 rate rows, 1 session row at time of writing).
  The `kowalski` DB user from `config.php` has `ALL PRIVILEGES` scoped to
  the single `kowalski_skycar` schema only (`SHOW GRANTS` confirmed no
  global privilege, no visible ability to `CREATE DATABASE`) — **this is a
  blocking decision for `/10x-plan`**: an integration suite running against
  this same schema will collide with existing dev data unless the plan
  either (a) requests broader grants to create/own a separate test schema,
  (b) wraps each test in a transaction that's rolled back, or (c) seeds/
  cleans up specific rows by ID and accepts shared-schema risk. No PDO
  SQLite driver is installed (`php -m` lists `pdo_mysql` only, no
  `pdo_sqlite`), so an in-memory SQLite swap is not available as an
  alternative without installing the extension first.
- **Incidental finding, relevant to Phase 2 (Risk #3) more than Phase 1, but
  worth flagging now since it touches the same boundary-helper functions
  Phase 1 will test**: PHP's effective `date.timezone` in this environment is
  `UTC` (confirmed via `php -i`; no `date_default_timezone_set()` call
  anywhere in `src/` or `public/` — grep came back empty), while MySQL's
  session/global `time_zone` is `SYSTEM`, which resolves to the OS's `CET`
  (confirmed: `php -r "echo date(...)` printed `10:44:08` at the same
  instant the OS `date` command and MySQL's `NOW()` both printed `11:44:08`
  — a reproducible 1-hour offset). `current_day_bounds()` /
  `current_week_bounds()` / `current_month_bounds()`
  (`src/sessions.php:212-235`) build their boundary strings from PHP's
  `date()`/`strtotime()` (UTC), then compare them against `ws.ended_at`
  values written via MySQL's `NOW()` (CET) — so any session timestamped
  within roughly the hour straddling midnight CET could be bucketed into the
  wrong day/week/month even though Phase 1's own risk (#1) is about
  "correct aggregation," not just the explicit boundary-timing risk (#3)
  owned by Phase 2. Recommendation for the plan: keep Phase 1's hand-computed
  test cases mid-day/mid-week (as the Risk Response Guidance for #1 already
  intends) so this doesn't block Phase 1, and explicitly hand this
  measurement off to Phase 2 rather than re-deriving it there.

## Detailed Findings

### Aggregation math (Risk #1)

- `period_hours_and_earnings()` (`src/sessions.php:65-114`) is the core
  primitive: given a user, a *current* hourly rate (used only for the
  in-progress-session top-up, not historical rows), and a `[start, end)`
  window, it sums `TIMESTAMPDIFF(SECOND, started_at, ended_at)` across closed
  sessions in that window and prices each session's hours against
  `RATE_AT_SESSION_END_SQL` — a correlated subquery resolving "the rate whose
  `effective_from` is the latest one `<= ws.ended_at`"
  (`src/sessions.php:9-11`), i.e. the rate in effect at the time the session
  *ended*, not the employee's current rate and not the rate at `started_at`.
- If a session is still open (`$activeSession !== null`), the function adds
  elapsed time *in PHP*, using `time()` and the session's
  `UNIX_TIMESTAMP(started_at)` (fetched via SQL, not PHP's `strtotime()`, to
  avoid the PHP/MySQL timezone mismatch noted above) — `src/sessions.php:91-108`.
  This only fires if `now` falls inside `[startTs, endTs)` computed via
  `strtotime($start)`/`strtotime($end)` on the *already-UTC-framed* boundary
  strings — consistent with the PHP-timezone note above, but self-consistent
  within this one function since both sides use PHP's `strtotime()`.
- `employee_summary()` (`src/sessions.php:116-135`) calls
  `period_hours_and_earnings()` three times — day/week/month — and is the
  function an integration test should call directly to assert `hours_today`,
  `earnings_today`, `hours_week`, `earnings_week`, `hours_month`,
  `earnings_month` in one shot. `employee_payroll_data()`
  (`src/sessions.php:137-143`) wraps it with `current_rate()` lookup and is
  what `public/api/payroll-overview.php:16-29` calls per employee for the
  admin view (Risk #6, out of this phase's scope).
- `daily_hours_and_earnings()` (`src/sessions.php:145-210`) is a *separate*
  per-day breakdown (used by `public/api/employee.php` for the admin
  single-employee drill-down, `public/api/employee.php:25-35`) — it `GROUP
  BY DATE(ws.ended_at)` rather than summing a single window, and has its own
  in-progress-session top-up logic duplicated with a slightly different
  implementation (string-prefix date comparison instead of
  `strtotime()`-based range comparison, `src/sessions.php:188` comment
  explains why). If Phase 1's test scope includes this function (test-plan
  §3 Phase 1 says "the aggregation math" generally, risk #1's evidence cites
  both `employee.php` and payroll endpoints), it needs its own hand-computed
  cases — it is not a thin wrapper around `period_hours_and_earnings()`.
- Boundary helpers: `current_day_bounds()` (midnight-to-midnight, local PHP
  day), `current_week_bounds()` (ISO week, Monday 00:00 to next Monday
  00:00, via `date('N')` and `strtotime('-N-1 days')`), `current_month_bounds()`
  (1st-of-month 00:00 to 1st-of-next-month 00:00) — `src/sessions.php:212-235`.
  These are already-shipped, already-reviewed code (not something Phase 1
  decides), confirmed by `context/archive/2026-12-02-employee-week-month-totals/plan.md:57-62,87`
  which explicitly names "Monday-start ISO week" and "calendar month" as the
  locked convention, previously verified only by manual curl/seed checks
  (`context/archive/2026-12-02-employee-week-month-totals/plan.md:172,180-182`),
  never by an automated test — this phase is the first automated coverage.

### Single-active-session invariant (Risk #2)

- `active_session()` (`src/sessions.php:13-27`) selects the one row (if any)
  with `user_id = ? AND ended_at IS NULL`.
- `start_session()` (`src/sessions.php:29-46`): calls `active_session()`
  first; if non-null, returns `null` (caller maps this to HTTP 409 —
  `public/api/clock-in.php:19-21`); otherwise inserts a new row with
  `started_at = NOW()`. There is **no transaction, no `SELECT ... FOR
  UPDATE`, no advisory lock, and no unique index** backing this check — it
  is a textbook check-then-act race under true concurrency.
- Database schema confirms no constraint exists to catch the race at the DB
  layer: `work_sessions` (`migrations/0004_create_work_sessions.sql:5-14`)
  has two plain (non-unique) indexes, `idx_user_started` and
  `idx_user_ended`, neither enforcing "at most one `ended_at IS NULL` row per
  `user_id`." MySQL 8.0 does not support partial/filtered unique indexes, so
  enforcing this at the DB level (if ever decided) would need either a
  generated/computed column or an application-level advisory lock — not
  something to introduce silently as part of a testing phase.
- This gap is **already a deliberate, documented, accepted decision**, not
  new information: `context/archive/2026-12-02-work-session-tracking/plan.md:29,41`
  and its `reviews/impl-review.md:87` both explicitly accept the TOCTOU
  character of this check, citing PRD Open Question 2 (still unresolved —
  `context/foundation/prd.md:131`) and precedent from the username-uniqueness
  check in `auth-and-users`. Phase 1's test should prove the *documented*
  behavior (second sequential Start → `409`/`null`), not attempt to
  retroactively close PRD Open Question 2 — that would be a silent product
  decision, which `CLAUDE.md` explicitly says not to make.
- `stop_session()` (`src/sessions.php:48-63`) is a no-op (`null` return →
  empty `200` response, `public/api/clock-out.php:19-21`) when there's no
  active session — relevant if Phase 1 also wants a "double stop" sequential
  case for symmetry, though that's not separately named as a risk in the
  test-plan.

### Test infrastructure / bootstrap decision

- **No test tooling exists today.** Confirmed by filesystem search
  (`find . -iname "composer*" -o -iname "phpunit*" -o -iname "*.phar"` — no
  results) and by `tech-stack.md`'s explicit "no Composer, no framework"
  constraint (`CLAUDE.md` "Locked tech stack" section).
- `.gitignore` already has placeholders for a future Composer-free PHPUnit
  setup: `/vendor/`, `composer.phar`, `.phpunit.result.cache`
  (`.gitignore:8-10`), and a comment flags them as "if you add PHPUnit or
  Composer later" — i.e. this was anticipated, not an accident to work
  around.
- PHP CLI available locally: **8.3.6** (`php -v`). `phpunit-10.phar`'s
  redirect target (`phpunit-10.5.67.phar`) is reachable over HTTPS from this
  environment (confirmed `curl -I` → `302` with a `Location` header,
  checked 2026-12-02) and PHPUnit 10.x officially supports PHP 8.1–8.3 — a
  Composer-free `.phar` download is a workable bootstrap path. No PEAR/PECL
  present as an alternative distribution channel.
- **MySQL 8.0.46** is already running locally via systemd
  (`service mysql status` → active) and already has the project's full
  schema applied (`migrations/0001`–`0004`, confirmed via `SHOW TABLES`).
  The `kowalski` user (credentials from the gitignored local `config.php`)
  has full privileges on `kowalski_skycar` only, confirmed via `SHOW
  GRANTS` — no evidence of privilege to create a sibling test database from
  this account. The schema currently holds live dev data (7 `users`, 6
  `employee_rates`, 1 `work_sessions` row, counted 2026-12-02) that a test
  run must not corrupt or leave side effects in.
- No PDO SQLite driver is installed (`php -m` → `pdo_mysql`, `mysqli`,
  `mysqlnd`; no `pdo_sqlite`), so an in-memory/lightweight DB substitute
  isn't available without an extension install — MySQL is the only
  realistic fixture target in this environment today, consistent with
  `test-plan.md` §4's "integration tests will need a seeded test schema"
  framing.
- No `.github/workflows/` directory exists yet (confirmed empty `find
  .github`), consistent with test-plan.md Phase 4 ("Wire the test suite into
  CI") being separately scoped and not started.

## Code References

- `src/sessions.php:9-11` — `RATE_AT_SESSION_END_SQL`, the per-session
  historical-rate correlated subquery.
- `src/sessions.php:13-27` — `active_session()`.
- `src/sessions.php:29-46` — `start_session()` (TOCTOU check-then-insert).
- `src/sessions.php:48-63` — `stop_session()`.
- `src/sessions.php:65-114` — `period_hours_and_earnings()`.
- `src/sessions.php:116-135` — `employee_summary()`.
- `src/sessions.php:137-143` — `employee_payroll_data()`.
- `src/sessions.php:145-210` — `daily_hours_and_earnings()` (separate
  per-day breakdown logic, not a thin wrapper).
- `src/sessions.php:212-235` — `current_day_bounds()` /
  `current_week_bounds()` / `current_month_bounds()`.
- `src/auth.php:66-77` — `current_rate()` (latest `effective_from <= NOW()`).
- `src/db.php:6-31` — `get_pdo()`, reads `config.php` at repo root, PDO with
  `ERRMODE_EXCEPTION` and `EMULATE_PREPARES => false`.
- `migrations/0004_create_work_sessions.sql:5-14` — `work_sessions` schema,
  no unique constraint on open sessions.
- `migrations/0002_create_employee_rates.sql:5-13` — insert-only
  `employee_rates` schema backing forward-only rate history.
- `public/api/clock-in.php:14-23`, `public/api/clock-out.php:14-23` — HTTP
  layer around `start_session()`/`stop_session()` (409 on double-start).
- `public/api/payroll-overview.php:16-29`, `public/api/employee.php:14-35` —
  callers of the aggregation functions (admin views, Risk #6, out of scope
  here but shows the functions' real call sites).
- `.gitignore:8-10` — pre-existing placeholders anticipating a Composer-free
  PHPUnit setup.
- `config.php` / `config.example.php` — local DB connection shape
  (gitignored; local dev values: `127.0.0.1:3306`, db `kowalski_skycar`,
  user `kowalski`).

## Architecture Insights

- The codebase consistently keeps business logic in plain `src/*.php`
  function files (no classes, no DI container) and HTTP endpoints in
  `public/api/*.php` as thin dispatch scripts that `require_once` the
  relevant `src/` file and call its functions directly
  (`public/api/clock-in.php:1-6` is representative of every endpoint). This
  means Phase 1's integration tests can call `src/sessions.php` functions
  directly against a real `PDO` connection without needing to go through
  HTTP at all — consistent with test-plan.md's Risk Response Guidance
  naming "integration (real/test MySQL schema, seeded sessions)" rather
  than an HTTP-level test for risks #1/#2.
  guidance.
- The "rate in effect at session end, not current rate" pattern
  (`RATE_AT_SESSION_END_SQL`) and the "Monday-start ISO week" /
  "calendar-month" boundary convention are both **already-shipped,
  already-reviewed decisions** from the `employee-week-month-totals`
  change, not things for this testing phase (or `/10x-plan` after it) to
  decide — Phase 1's job is to lock them in with hand-computed assertions,
  not re-derive the convention.
- The TOCTOU gap in `start_session()` is a *repeated, deliberate* pattern in
  this codebase (same shape as the username-uniqueness check in
  `auth-and-users`), not an oversight specific to sessions — both are
  explicitly accepted given the project's single-workshop scale and PRD
  Open Question 2's deferral. A future reviewer should not flag this as a
  "new" bug; it's known debt with a paper trail.

## Historical Context (from prior changes)

- `context/archive/2026-12-01-auth-and-users/` — established the
  `employee_rates` insert-only history table and resolved PRD Open Question
  1 (forward-only rate application); explicitly scoped PRD Open Question 2
  (double clock-in) *out* as belonging to a later change
  (`research.md:63`).
- `context/archive/2026-12-02-work-session-tracking/` — implemented
  `start_session()`/`stop_session()`/`active_session()` and the `409`
  check-then-insert guard; explicitly documents the TOCTOU acceptance
  (`plan.md:29,41`) and that it was verified only by a manual curl sequence
  (`plan.md:251`), never an automated test — this is exactly the gap Phase 1
  closes.
- `context/archive/2026-12-02-employee-week-month-totals/` — implemented
  `period_hours_and_earnings()`, the three boundary helpers, and the
  per-session historical-rate pricing; resolved the week-start-day Unknown
  (`roadmap.md:100`) as Monday-start ISO week; explicitly notes "No test
  runner exists in this stack" and that verification was manual
  (`plan.md:172`) — again, the exact gap this phase closes.
- `context/archive/2026-12-02-admin-payroll-review/` — consumed
  `employee_payroll_data()` for the admin overview; out of this phase's risk
  scope (#1/#2) but confirms the function's only other caller besides tests
  will be `payroll-overview.php`.

## Related Research

- None yet under `context/changes/**/research.md` for this change prior to
  this document.

## Open Questions

- **Test-database isolation strategy** (blocking for `/10x-plan`, not
  resolvable by research alone): the only local MySQL account available
  (`kowalski`) is scoped to the single `kowalski_skycar` schema already
  holding live dev data. The plan must pick one of: (a) grant `kowalski` (or
  a new user) rights to create/own a separate test schema, (b) wrap each
  test in a transaction rolled back at teardown, or (c) seed/clean up by
  explicit ID within the shared schema. This is a setup decision, not a
  code-behavior question, so it's surfaced here rather than answered.
- **`daily_hours_and_earnings()` scope**: is this function in Phase 1's
  "aggregation math" scope (it's cited by the same Risk #1 evidence trail
  and shares the rate-pricing logic), or deferred since the test-plan's
  Risk Response Guidance for #1 describes `period_hours_and_earnings()`-
  style window totals specifically? Flagging for the plan to decide
  explicitly rather than silently including or excluding it.
- **PHP/MySQL timezone mismatch** (UTC vs. CET, detailed in Summary) is
  real and reproducible in this environment today, but is Risk #3's
  concern (Phase 2), not Risk #1/#2's. Noted here only so Phase 2 doesn't
  have to re-discover it; Phase 1 should keep its own boundary test cases
  mid-day/mid-week to avoid inheriting Phase 2's scope.
