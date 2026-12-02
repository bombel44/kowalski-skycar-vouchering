<!-- IMPL-REVIEW-REPORT -->
# Implementation Review: Auth and Users Implementation Plan

- **Plan**: context/changes/auth-and-users/plan.md
- **Scope**: Full plan
- **Reviewed phases**: 1, 2, 3, 4, 5
- **Date**: 2026-12-01
- **Verdict**: APPROVED
- **Findings**: 0 critical, 1 warning, 3 observations

**Context**: This is a second, full-plan pass, run after an earlier review (same file, prior version) found and triaged 7 findings (F1-F7: uncaught-exception leakage, missing username/hourly_rate validation, a TOCTOU race on username uniqueness, a PRD/CLAUDE.md doc-consistency gap, an accepted N+1 WONTFIX, and a JS bootstrap-idiom fix). All 7 were re-verified live in this pass (php -l, a full login→me→logout→me(401) cycle, FR-012 isolation on both an existing and a nonexistent id, deactivation blocking login, two rate updates producing two history rows) and confirmed still sound with no regressions — they are not re-listed below. Findings F1-F4 here are new, found during this pass.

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

### F1 — Employee creation accepts an empty/missing password

- **Severity**: ⚠️ WARNING
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Safety & Quality
- **Location**: public/api/employees.php:34-36
- **Detail**: `$password = $input['password'] ?? '';` is passed straight into `create_employee()` → `password_hash()` with no emptiness/length check. An admin request with `password` omitted or `""` creates a real, active account whose password is the empty string — `password_verify('', $hash)` succeeds, so anyone who knows (or guesses) the username can log in with no password. The sibling username check two lines below this already rejects `''` — password has no equivalent guard.
- **Fix**: Reject empty/missing `password` with `400`, mirroring the username validation already present in the same POST handler (and in `employee.php`'s PATCH, if a password-change path is ever added there).
- **Decision**: FIXED (added `if ($password === '') { 400 }` check in employees.php POST, right after the username check)

### F2 — Missing or non-numeric `id` on employee.php silently becomes `0` instead of `400`

- **Severity**: 👁️ OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Safety & Quality
- **Location**: public/api/employee.php:11
- **Detail**: `$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;` — a request with no `id` or a non-numeric `id` (e.g. `id=abc`) silently casts to `0` rather than failing with `400`. Not exploitable (a non-admin gets `403` since `0` never matches their own id; an admin gets `404` since no user has id `0`), but it's a silent-coercion gap in an endpoint that otherwise validates its other inputs explicitly (username, hourly_rate).
- **Fix**: If `id` is missing or non-numeric, return `400` explicitly instead of defaulting to `0`.
- **Decision**: FIXED (added `ctype_digit($_GET['id'])` check after the auth call in both the GET and PATCH branches)

### F3 — PATCH with only unrecognized keys silently no-ops and returns 200

- **Severity**: 👁️ OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Pattern Consistency
- **Location**: public/api/employee.php:42-91
- **Detail**: The `empty($input)` guard at line 42 only rejects a fully empty body. A body like `{"foo":"bar"}` passes that guard, matches none of the `username`/`active`/`hourly_rate` branches, changes nothing, and still returns `200` with the unchanged record — giving the caller a false impression that an update happened.
- **Fix**: Validate that at least one of `username`/`active`/`hourly_rate` is present in the body, else `400`.
- **Decision**: FIXED (replaced the `empty($input)` check with `array_intersect_key()` against the three recognized keys)

### F4 — login.php doesn't validate that `username`/`password` are strings before use

- **Severity**: 👁️ OBSERVATION
- **Impact**: 🏃 LOW — quick decision; fix is obvious and narrowly scoped
- **Dimension**: Pattern Consistency
- **Location**: public/api/login.php:15-18
- **Detail**: `employees.php`/`employee.php` validate input shape explicitly (post F2/F3); `login.php` does not — `$input['username']` could be a JSON array/object, which trips `verify_login(PDO $pdo, string $username, ...)`'s `string` type-hint and throws a `TypeError`. This is already caught cleanly by the global exception handler (`src/bootstrap.php`) and returns a generic `500`, so there's no information leak or crash — just an imprecise status code (`500` instead of `400`) for a malformed request.
- **Fix**: Add `if (!is_string($username) || !is_string($password))` → `400`, for status-code precision consistent with the validation style in the other two endpoints.
- **Decision**: FIXED (added the is_string() check right after reading username/password from the request body)

## Verification performed this pass

- `php -l` clean on all 10 touched PHP files; `node --check` clean on `public/js/app.js`.
- `DESCRIBE users` / `DESCRIBE employee_rates` match the migration contracts; `git check-ignore -q migrations/0003_seed_admin.sql` passes.
- Live against local MySQL (test fixtures created and cleaned up afterward): full `login → me → logout → me(401)` cycle; FR-012 isolation returns `403` (not `404`) for both another employee's real id and a nonexistent id; deactivation blocks the next login with `401`; two sequential rate updates produced two `employee_rates` rows with `current_rate()` reflecting only the latest.
- Confirmed `session_regenerate_id(true)` (login.php:24) executes before `$_SESSION['user']` is written (login.php:26).
- Two parallel sub-agent passes: a file-by-file plan-drift check (all 5 phases MATCH, no new drift/missing/undocumented-extra items) and a security/quality/pattern scan (no SQL injection, no XSS, consistent authz boundaries, consistent endpoint shape across all 5 `public/api/*.php` files — only F1-F4 above are new).
