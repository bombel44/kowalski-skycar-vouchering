<!-- IMPL-REVIEW-REPORT -->
# Implementation Review: Testing: Aggregation & Session Integrity

- **Plan**: context/changes/testing-aggregation-session-integrity/plan.md
- **Scope**: Full plan
- **Reviewed phases**: 1, 2, 3
- **Date**: 2026-12-02
- **Verdict**: APPROVED
- **Findings**: 0 critical, 1 warning, 2 observations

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

### F1 — Duplicate test-case names silently overwrite each other

- **Severity**: ⚠️ WARNING
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Safety & Quality
- **Location**: tests/run.php:17-23
- **Detail**: The runner keys `$cases` by test name across all discovered files (`$cases[$name] = $fn`). If a future test file reuses an existing name string (e.g. a copy-pasted case with an unedited name), the later one silently overwrites the earlier one in the array — one test case vanishes from the run with no warning, no error, and a misleadingly lower total. No collision exists today across the 3 current files, but nothing guards against one in the future.
- **Fix**: Detect a duplicate key before overwriting (e.g. `if (isset($cases[$name])) { throw ... }`) so a future collision fails loudly instead of silently dropping a test.
- **Decision**: FIXED (tests/run.php:20-25 — duplicate-name check added, fails loudly with file + name)

### F2 — Rate-change test has a narrow month-rollover flake window

- **Severity**: ℹ️ OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Safety & Quality
- **Location**: tests/Integration/aggregation.php:51-94
- **Detail**: The per-session historical-rate case places the rate change and both sessions as fractions of the elapsed month-to-date span, specifically to stay inside the current month regardless of what day it runs on. If the suite runs within roughly the first 5-10 minutes after midnight on the 1st of a month, the computed `$span` is near-zero, which can push `$sessionAEnd` before `$monthStart` and change what the test actually measures. Very low probability, not a defect in the code under test, and the implementation's existing `research.md` already names a different, unrelated PHP/MySQL timezone gap for Phase 2 to be aware of — this is a separate, narrower edge case specific to this one test's own time arithmetic.
- **Fix**: Not urgent. If this suite is ever run on a tight CI cron near midnight, clamp `$span` to a minimum (e.g. skip or shift the case when `$span` is implausibly small).
- **Decision**: FIXED — rewrote the case to use a self-contained relative-day window (same pattern as case 7) instead of anchoring to `current_month_bounds()`/elapsed-span fractions, fully removing the flake window rather than narrowing it.

### F3 — harness-smoke.php's comment claims a run-order guarantee the runner doesn't provide

- **Severity**: ℹ️ OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Safety & Quality
- **Location**: tests/Integration/harness-smoke.php:1-5; tests/run.php:12-13
- **Detail**: The smoke test's header comment says it proves the isolation guarantee "before any risk-specific test relies on it," but `run.php` discovers files via alphabetically-sorted `glob()`, so `aggregation.php` actually runs before `harness-smoke.php`. This is harmless today — every test gets its own independent transaction via `run_test()`, so no test actually depends on execution order — but the comment overstates an ordering guarantee that doesn't exist, which could mislead a future reader into thinking order matters.
- **Fix**: Adjust the comment to state that isolation is proven per-test (not via run order), since each test's transaction is independent regardless of discovery order.
- **Decision**: FIXED (tests/Integration/harness-smoke.php:1-5 — comment reworded to describe per-test isolation, not run order)
