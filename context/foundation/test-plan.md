# Test Plan

> Phased test rollout for this project. Strategy is frozen at the top
> (§1–§5); cookbook patterns at the bottom (§6) fill in as phases ship.
> Read before writing any new test.
>
> Refresh: re-run `/10x-test-plan --refresh` when stale (see §8).
>
> Last updated: 2026-12-02

## 1. Strategy

Tests follow three non-negotiable principles for this project:

1. **Cost × signal.** The cheapest test that gives a real signal for the
   risk wins. Do not promote to e2e because e2e "feels safer." Do not put a
   vision model on top of a deterministic visual diff that already catches
   the regression.
2. **User concerns are first-class evidence.** Risks anchored in "the
   team is worried about X, and the failure would surface somewhere in
   area Y" carry the same weight as PRD lines or hot-spot data.
3. **Risks are scenarios, not code locations.** This plan documents *what
   could fail* and *why we believe it's likely* — drawn from documents,
   interview, and codebase *signal* (churn, structure, test base). It does
   NOT claim to know which line owns the failure. That knowledge is
   produced by `/10x-research` during each rollout phase. If the plan and
   research disagree about where the failure lives, research is the
   ground truth.

Hot-spot scope used for likelihood weighting: `src/`, `public/`, `migrations/`
(excluding `context/`, docs, and the `.sql.example` seed template).

## 2. Risk Map

The top failure scenarios this project must protect against, ordered by
risk = impact × likelihood. Risks are failure scenarios in user / business
terms, not test names. The Source column cites the *evidence that surfaced
this risk* — never a specific file as "where the failure lives" (that is
research's job, see §1 principle #3).

| # | Risk (failure scenario) | Impact | Likelihood | Source (evidence — not anchor) |
|---|---|---|---|---|
| 1 | Hours/earnings aggregation at day/week/month boundaries is computed incorrectly, producing wrong payroll figures | High | High | interview Q3 ("hours/earnings aggregation SQL" — low confidence area); PRD guardrail "incorrect payroll numbers are worse than not having the app"; roadmap S-02 unknown on week-start convention; hot-spot dir `src/` (17 commits/30d) |
| 2 | Two near-simultaneous Start requests for the same employee both succeed, creating overlapping sessions and inflating paid hours | High | Medium | PRD Open Question 2 (double clock-in explicitly deferred/unresolved); interview Q1 (top stated worry); hot-spot dir `src/` (17 commits/30d) |
| 3 | A session that spans a day/week/month boundary (e.g. around midnight) is filed into the wrong period due to a server/DB timezone mismatch | High | Medium | interview Q2 (past-incident pattern cited); hot-spot dirs `src/`, `public/api/` |
| 4 | An employee views or retrieves another employee's hours, rate, or earnings through an endpoint that checks authentication but not resource ownership (IDOR) | High | Medium | PRD FR-012 and Access Control guardrail ("employee must never view another employee's data"); abuse lens (mandatory — product has auth + client-supplied identifiers); hot-spot dir `public/api/` (20 commits/30d aggregate) |
| 5 | A rate change retroactively alters already-computed past earnings instead of applying forward-only | High | Low | PRD Open Question 1 resolution (forward-only via `employee_rates` history); archive `auth-and-users` plan |
| 6 | An employee with zero sessions in a requested period is shown as an error or omitted from the admin payroll view instead of a zero row | Medium | Medium | PRD US-02 acceptance criterion ("employee with no sessions shows zero, not an error or missing row"); archive `admin-payroll-review` plan |

**Challenger findings:** No risk was dropped outright. An AI-native test
layer was considered and excluded — this product has no AI/LLM-facing
feature (tech-stack hints: `has_ai: false`), so a deterministic
integration-test layer already gives full signal for every risk above; an
AI-native phase would not catch anything the cheaper layer misses. A
brute-force/rate-limit abuse risk was considered and excluded — small,
admin-provisioned user base, no evidence of a resource-abuse surface
beyond what Risk #4 already covers.

### Risk Response Guidance

| Risk | What would prove protection | Must challenge | Context `/10x-research` must ground | Likely cheapest layer | Anti-pattern to avoid |
|---|---|---|---|---|---|
| #1 | For a known set of Start/Stop timestamps and a known hourly rate, computed daily/weekly/monthly hours and earnings match an independently hand-computed expected value, including at week/month edges | The week/month boundary convention (e.g. Monday-start ISO week) actually implemented matches what was assumed — verify, don't assume | Where day/week/month boundaries are computed (PHP vs. SQL), what the boundary convention actually is, how a session spanning a boundary is bucketed | integration (real/test MySQL schema, seeded sessions) | Asserting the computed total matches "whatever the query currently returns" (oracle problem) instead of an independently hand-computed expected value |
| #2 | A second Start request for an employee who already has an open session does not create a second open session, including under near-simultaneous requests | "Checking for an active session before inserting a new one is sufficient" — this is check-then-act; verify whether a DB-level constraint exists or the guard is purely application-level | Whether a unique constraint/lock exists on open sessions per employee, or only an application-level check | integration (sequential double-Start first; concurrent/race test only if research confirms no DB-level constraint) | Testing only two sequential HTTP calls and declaring the concurrency question answered — sequential and concurrent are different failure modes |
| #3 | A session with explicit boundary-edge timestamps (e.g. just before/after midnight) lands in the day/week/month bucket consistent with the app's intended business-day definition | "App server and MySQL use the same timezone" — don't assume, verify | PHP timezone config vs. MySQL session timezone vs. column types (DATETIME vs TIMESTAMP) used for `started_at`/`ended_at` | integration (seed explicit edge-case timestamps, assert bucket) | Testing only with timestamps safely mid-day — boundary cases are the entire point of this risk |
| #4 | An authenticated employee calling an employee-data endpoint with another employee's identifier receives a denial, not that employee's data | "Being logged in as any valid user is sufficient to call this endpoint" — ownership must be checked per-request, not just role | Which endpoints accept a client-supplied identifier, how role vs. ownership is currently distinguished in the auth layer | integration/contract (HTTP-level, authenticated as employee A requesting employee B's id) | Testing only the admin-allowed path and the "no id provided" path — skipping the adversarial "wrong id, right role" case entirely |
| #5 | Changing an employee's hourly rate today does not alter already-computed earnings for past days/weeks/months; new earnings use the new rate only from its effective date forward | "The aggregation query always joins against the current rate" — verify it resolves rate-in-effect-at-session-time, not rate-at-query-time | How the rate-in-effect-at-session-time is resolved inside the aggregation logic | integration (seed two rates with different `effective_from`, sessions on both sides, assert past earnings don't shift) | Asserting against whatever the current query returns rather than a hand-computed expected total from the rate history |
| #6 | An employee with zero sessions in the requested period appears in the admin payroll view with 0 hours / 0 earnings, not an error and not absent from the list | "Every employee row comes from a join that only succeeds when sessions exist" — an inner join would silently drop zero-session employees | How the payroll-overview query joins employees to sessions (inner vs. outer) | integration (seed an employee with zero sessions in the queried period) | Testing only employees that already have sessions — the whole risk is about the one that has none |

## 3. Phased Rollout

Each row is a discrete rollout phase that will open its own change folder
via `/10x-new`. Status moves left-to-right through the values below; the
orchestrator updates Status as artifacts appear on disk.

| # | Phase name | Goal (one line) | Risks covered | Test types | Status | Change folder |
|---|---|---|---|---|---|---|
| 1 | Critical-path aggregation & session integrity | Bootstrap a Composer-free test runner and prove the aggregation math and single-active-session invariant, the two highest-impact, zero-coverage risks | #1, #2 | integration | complete | `context/changes/testing-aggregation-session-integrity/` |
| 2 | Boundary & rate-correctness hardening | Lock in day-boundary/timezone bucketing and forward-only rate application so they can't silently regress | #3, #5 | integration | not started | — |
| 3 | Access-control & admin-view integration | Defend the cross-employee isolation guarantee and the admin payroll view's zero-session edge case at the HTTP/endpoint level | #4, #6 | integration/contract (HTTP-level) | not started | — |
| 4 | Quality-gates wiring | Wire the test suite into CI so every PR runs it before auto-deploy-on-merge, closing the roadmap's parked CI gap | cross-cutting | gates | not started | — |

**Status vocabulary** (fixed — parser literals): `not started` → `change opened` → `researched` → `planned` → `implementing` → `complete`.

Order rationale: Phase 1 attacks the two highest-impact, highest-churn,
currently-zero-coverage risks and bootstraps the only infrastructure every
later phase needs. Phase 2 extends the same harness to boundary/regression-
lock risks. Phase 3 moves to the HTTP/endpoint layer since access-control
checks need a running request cycle, a step up in cost justified by the
guardrail it protects. Phase 4 locks the floor in CI so none of the above
can silently regress once shipped — and directly closes the "Parked:
Minimal CI/CD" item already noted in `context/foundation/roadmap.md`.

## 4. Stack

| Layer | Tool | Version | Notes |
|---|---|---|---|
| unit + integration | Custom dependency-free PHP runner (`tests/run.php` + `tests/support.php`) | n/a — hand-rolled, no package version | PHPUnit 9/10/11 all require the `dom`/`mbstring`/`xmlwriter` extensions; none are installed in this environment and installing them needs `sudo` (unavailable), so Phase 1 shipped a Composer-free custom runner instead of PHPUnit — see §6.2 |
| DB fixtures | Per-test transaction rollback against the existing `kowalski_skycar` schema | — | The only local DB user (`kowalski`) lacks privilege to create a separate test schema; Phase 1 isolates via `BEGIN`/`ROLLBACK` per test (`run_test()` in `tests/support.php`) rather than a separate test DB |
| API/HTTP-level testing | none yet — see Phase 3 | — | No framework test client exists (plain PHP endpoints); Phase 3 must pick a Composer-free way to drive HTTP requests against a local PHP server |
| e2e | not planned | — | No rollout phase currently proposes browser-level e2e; the identified risks are all server-side logic/data risks, not UI-rendering risks |
| CI | none yet — see Phase 4 | — | `tech-stack.md` names GitHub Actions auto-deploy-on-merge as intended; `.github/workflows/` does not exist yet |

**Stack grounding tools (current session):**
- Docs: none available in current session (no Context7 or framework-docs MCP exposed); checked: 2026-12-02
- Search: none available in current session as a dedicated search MCP; generic `WebSearch` tool is available as a fallback for official PHPUnit/PHP docs when Phase 1 starts; checked: 2026-12-02
- Runtime/browser: not available in current session; not used — no rollout phase currently needs browser-level testing; checked: 2026-12-02
- Provider/platform: none available in current session (no GitHub/Cloudflare/Supabase MCP exposed); checked: 2026-12-02

## 5. Quality Gates

| Gate | Where | Required? | Catches |
|---|---|---|---|
| integration suite (aggregation + session integrity) | local + CI | required after §3 Phase 1 | payroll-math and double-session regressions |
| integration suite (boundary + rate correctness) | local + CI | required after §3 Phase 2 | timezone/boundary and retroactive-rate regressions |
| integration/contract suite (access control + admin view) | local + CI | required after §3 Phase 3 | cross-employee data leaks and zero-session display bugs |
| CI pipeline (GitHub Actions) | CI on PR, before merge | required after §3 Phase 4 | any of the above regressing silently on a future PR |

## 6. Cookbook Patterns

How to add new tests in this project. Each sub-section is filled in once
the relevant rollout phase ships; before that, the sub-section reads
"TBD — see §3 Phase N."

### 6.1 Adding a unit test

- Not applicable. Phase 1 confirmed an integration-first approach: every business-logic function is a plain PDO function with no seam to unit-test in isolation from the database, so no unit-test pattern was introduced.

### 6.2 Adding an integration test

- Add a case to the array returned by a file under `tests/Integration/` (or create a new file there) in the shape `'<descriptive name>' => function (PDO $pdo): void { ... }`. Each case runs inside its own DB transaction via `run_test()` (`tests/support.php`), which rolls back automatically — seed fixtures with `seed_employee()`/`seed_rate()`/`seed_closed_session()`/`seed_open_session()` (direct `INSERT`s; never `create_employee()`/`set_employee_rate()`, which open their own transaction and would conflict with the wrapping one). Assert with `assert_true()`/`assert_same()`/`assert_float_within()` (the last for anything derived from elapsed wall-clock time). Run the whole suite with `php tests/run.php`; it exits non-zero on any failure, and fails loudly on a duplicate test-case name rather than silently dropping one. Shipped in Phase 1 (`context/changes/testing-aggregation-session-integrity/`) — see `tests/Integration/aggregation.php` and `tests/Integration/session-integrity.php` for worked examples.

### 6.3 Adding an e2e test

- Not planned — no rollout phase currently proposes browser-level e2e (see §4).

### 6.4 Adding a test for a new API endpoint

- TBD — see §3 Phase 3 for the access-control/admin-view HTTP-level pattern (Risk #4, #6).

### 6.5 Adding a test for a rate/boundary edge case

- TBD — see §3 Phase 2 for the day-boundary and forward-only-rate pattern (Risk #3, #5).

### 6.6 Per-rollout-phase notes

- **Phase 1** (`context/changes/testing-aggregation-session-integrity/`): PHPUnit 9/10/11 all require the `dom`/`mbstring`/`xmlwriter` PHP extensions; none are installed in this environment and installing them needs `sudo` (unavailable). Bootstrapped a dependency-free custom runner instead (`tests/run.php`, `tests/support.php`) — see §6.2. Isolation is per-test transaction rollback against the existing `kowalski_skycar` schema, not a separate test DB, since the only local DB user lacks schema-creation privilege. A real PHP(UTC)/MySQL(CET) timezone mismatch was found while seeding in-progress-session fixtures — worked around at the test-fixture level (seeding timestamps via MySQL's own `NOW() - INTERVAL`); it's Risk #3's concern (Phase 2), not fixed here.

## 7. What We Deliberately Don't Test

Exclusions agreed during the rollout (Phase 2 interview, Q5). Future
contributors should respect these unless the underlying assumption changes.

- **Static HTML shells** (admin/employee/login page markup) — low risk, rarely changes, no business logic. Re-evaluate if a shell starts embedding conditional logic. (Source: Phase 2 interview Q5.)
- **CSS/visual styling** — not business-critical for a single-workshop internal tool. Re-evaluate if the product gains external/customer-facing surfaces. (Source: Phase 2 interview Q5.)

## 8. Freshness Ledger

- Strategy (§1–§5) last reviewed: 2026-12-02
- Stack versions last verified: 2026-12-02
- AI-native tool references last verified: n/a (no AI-native layer in this rollout)

Refresh (`/10x-test-plan --refresh`) when:

- a new top-3 risk surfaces from the roadmap or archive,
- a recommended tool's `checked:` date is older than three months,
- the project's tech stack changes (new framework, new test runner),
- §7 negative-space no longer matches what the team believes.
