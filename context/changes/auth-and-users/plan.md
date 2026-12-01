# Auth and Users Implementation Plan

## Overview

Build the login + user/role-management slice of Kowalski Skycar Vouchering from scratch: a `users` table and a forward-only rate-history table, shared PHP auth/session helpers, REST JSON endpoints for login/logout/session-check and employee CRUD, and the minimal vanilla-JS frontend (login page, admin employee-management page, employee own-profile page).

## Current State Analysis

Nothing exists yet. `public/api/` and `src/` are empty placeholders (`.gitkeep` only); `public/index.html`, `public/css/style.css`, and `public/js/app.js` are static placeholders stating nothing is implemented. `config.example.php` defines the DB-credential shape but `config.php` itself doesn't exist (gitignored). There is no schema, no migrations directory, no composer.json, and no test runner — see `context/changes/auth-and-users/research.md` for the full grounding. This plan establishes the first precedent for file layout, endpoint shape, and schema in the repo.

## Desired End State

An admin can log in, create an employee account (setting username, password, and hourly rate), see the list of employees with their current rate and active/inactive status, deactivate an employee, rename one, and update an employee's hourly rate (as a forward-only change, not an overwrite). An employee can log in and see only their own username and current hourly rate. Neither role can reach the other's data through the API, verified by a direct request for another user's record returning 403. Hours worked, earnings, and Start/Stop tracking are explicitly out of scope — this plan only covers identity, roles, and rate assignment.

Verification: log in as the seeded admin, create an employee through the admin UI, log in as that employee in a different browser/session, confirm the employee sees only their own data, and confirm a direct `GET /api/employee.php?id=<other-id>` as that employee returns 403.

### Key Discoveries:

- `src/` is reserved for shared PHP includes (DB connection, session/auth helpers) and `public/api/` for REST endpoints — intent recorded in `context/changes/bootstrap-verification/verification.md`, not yet enforced by any code.
- Tech stack locks the mechanism, not just the preference: `password_hash`/`password_verify` + native `$_SESSION`, no Composer, no framework (`context/foundation/tech-stack.md:31`).
- PRD Open Question 1 (rate retroactivity) sits inside this change's scope (FR-002) and is now resolved: forward-only (see Key Decisions below) — requires a rate-history table, not a single overwritable column.

## What We're NOT Doing

- Start/Stop time tracking (FR-007/008) and any hours/earnings calculation or display (FR-003/004/005/009/011) — a future change owns these; this change only stores identity, role, active flag, and rate history.
- A UI or endpoint to browse past rate values/effective dates — the rate history table exists so the *current* rate is always correct, but only the current rate is ever exposed; historical rates are stored, not surfaced.
- Employee self-service password reset or "change my own password" — only admin-set passwords exist in this change.
- Login lockout or failed-attempt rate-limiting — explicitly deferred per the Lockout decision below.
- Idle-timeout or "remember me" session behavior — relies entirely on PHP's default session-cookie lifetime (expires on browser close).
- Multiple admin accounts, admin-creates-admin UI, or any multi-tenant/multi-workshop support (PRD non-goal).
- Email-based invites, notifications, or password delivery — this stack has no email infrastructure; the admin relays credentials out-of-band.

## Implementation Approach

Follow the standard schema → helpers → API → client sequence. Schema first because the forward-only rate decision shapes everything downstream (a single `hourly_rate` column would have been wrong). Shared `src/` helpers next so every endpoint enforces session/role checks identically — this is where the FR-012 isolation guarantee actually lives, so it has to be centralized rather than reimplemented per endpoint. Auth endpoints before employee-management endpoints because employee-management endpoints depend on `require_role()`/`require_login()` already existing. Frontend last, once there's something real to call.

## Critical Implementation Details

- **Isolation guarantee is a status code, not a filter.** `GET /api/employee.php?id=<id>` for a non-owner, non-admin caller must return `403`, not `404` or a filtered/empty body — this makes FR-012 explicitly testable (the automated check in Phase 4 asserts on this exact code) rather than merely implied by "the employee wouldn't know the ID."
- **Session fixation.** `login.php` must call `session_regenerate_id(true)` before writing `$_SESSION['user']`, so a pre-login session ID can't be reused post-authentication.
- **Login error message is identical for "wrong password" and "deactivated account."** Returning a different message for a deactivated account would let a caller enumerate which usernames are active — both cases return the same generic `401 {"error": "invalid credentials"}`.
- **Current-rate lookup**: `SELECT hourly_rate FROM employee_rates WHERE user_id = ? AND effective_from <= NOW() ORDER BY effective_from DESC LIMIT 1`. A naive "most recently inserted row" query would break the moment a future-dated rate change is ever introduced; anchoring on `effective_from <= NOW()` is what makes the forward-only semantics actually forward-only.

## Phase 1: Schema, config, and admin seed

### Overview

Establish the `users` and `employee_rates` tables and a one-time path to create the first admin account, since there is no public sign-up and no UI feature can create the very first user.

### Changes Required:

#### 1. Users table

**File**: `migrations/0001_create_users.sql`

**Intent**: Canonical identity table for both roles — admin and employee are rows in the same table, distinguished by `role`.

**Contract**:
```sql
CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin', 'employee') NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### 2. Rate-history table

**File**: `migrations/0002_create_employee_rates.sql`

**Intent**: Store every rate assignment as an insert-only history so updates are forward-only — this is the direct consequence of the Rate Change decision (Key Decisions below).

**Contract**:
```sql
CREATE TABLE employee_rates (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  hourly_rate DECIMAL(8,2) NOT NULL,
  effective_from DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_user_effective (user_id, effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

#### 3. Admin seed template

**File**: `migrations/0003_seed_admin.sql.example`

**Intent**: One-time bootstrap for the first admin account. Tracked as `.example` so a real password hash never lands in version control; the admin copies it to a real (gitignored) filename and fills in a locally-generated hash before running it once.

**Contract**: An `INSERT INTO users (username, password_hash, role, active) VALUES ('admin', '<PASTE_HASH_HERE>', 'admin', 1);` statement, preceded by a comment block instructing: generate the hash via `php -r "echo password_hash('your-chosen-password', PASSWORD_DEFAULT) . PHP_EOL;"`, paste it in place of `<PASTE_HASH_HERE>`, save as `migrations/0003_seed_admin.sql`, run once against the target database, then delete the local copy if desired.

#### 4. Gitignore the real seed file

**File**: `.gitignore`

**Intent**: Prevent a real password hash from ever being committed.

**Contract**: Add the line `migrations/0003_seed_admin.sql` (exact filename; the `.example` template stays tracked).

### Success Criteria:

#### Automated Verification:

- `mysql < migrations/0001_create_users.sql` and `mysql < migrations/0002_create_employee_rates.sql` apply cleanly against a local MySQL 8.0 instance with no errors
- `git check-ignore -q migrations/0003_seed_admin.sql` exits 0 (confirms the real seed file would be ignored)

#### Manual Verification:

- `DESCRIBE users;` and `DESCRIBE employee_rates;` via a MySQL client show the expected columns, types, and constraints
- After filling in a real hash and running `migrations/0003_seed_admin.sql.example` (copied to the real filename) once, `SELECT * FROM users WHERE role = 'admin';` shows exactly one row

---

## Phase 2: Shared PHP helpers

### Overview

Centralize DB access, JSON request/response handling, session/role checks, and the account/rate business logic so every endpoint in later phases is a thin dispatch script rather than reimplementing these concerns.

### Changes Required:

#### 1. DB connection factory

**File**: `src/db.php`

**Intent**: One PDO instance per request, built from `config.php`, instead of every endpoint opening its own connection.

**Contract**: `function get_pdo(): PDO` — lazily creates and returns a singleton `PDO` using the DSN built from `config.php`'s `db.host`/`db.port`/`db.name`/`db.charset`, with `PDO::ATTR_ERRMODE = PDO::ERRMODE_EXCEPTION` and `PDO::ATTR_EMULATE_PREPARES = false`.

#### 2. JSON request/response helpers

**File**: `src/http.php`

**Intent**: Give every endpoint the same request/response shape so the API is consistent without a framework enforcing it.

**Contract**: `function json_response(array $data, int $status = 200): void` (sets `Content-Type: application/json`, calls `http_response_code($status)`, echoes `json_encode($data)`, exits) and `function json_input(): array` (reads `php://input`, `json_decode` as associative array, returns `[]` on invalid/empty JSON).

#### 3. Session and role checks

**File**: `src/session.php`

**Intent**: One place enforcing "who is logged in" and "are they allowed here" — this is where the FR-012 isolation guarantee is centrally enforced rather than left to each endpoint to get right independently.

**Contract**: `function start_app_session(): void` (calls `session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax'])` then `session_start()` — no custom lifetime override, per the Session decision); `function current_user(): ?array` (reads `$_SESSION['user']`, shape `{id, username, role}`, or `null`); `function require_login(): array` (calls `current_user()`, on `null` sends `401 {"error": "not logged in"}` via `json_response()` and exits, otherwise returns the user array); `function require_role(string $role): array` (calls `require_login()`, on role mismatch sends `403 {"error": "forbidden"}` and exits, otherwise returns the user array).

#### 4. Account and rate business logic

**File**: `src/auth.php`

**Intent**: Hold password/account/rate logic so endpoint files stay thin dispatch scripts.

**Contract**:
- `function verify_login(PDO $pdo, string $username, string $password): ?array` — looks up the user by username, returns the row only if `active = 1` and `password_verify()` succeeds, else `null` (inactive accounts fail login exactly like wrong passwords, per the Deactivation and login-message decisions).
- `function create_employee(PDO $pdo, string $username, string $password, float $hourlyRate): int` — inserts a `users` row (`role = 'employee'`, `active = 1`, `password_hash()`), then inserts the first `employee_rates` row with `effective_from = NOW()`, returns the new user id.
- `function set_employee_rate(PDO $pdo, int $userId, float $hourlyRate): void` — inserts a new `employee_rates` row with `effective_from = NOW()`; never updates an existing row (forward-only).
- `function current_rate(PDO $pdo, int $userId): ?float` — runs the query in Critical Implementation Details (latest row with `effective_from <= NOW()`).
- `function set_employee_active(PDO $pdo, int $userId, bool $active): void` and `function rename_employee(PDO $pdo, int $userId, string $newUsername): void` — straightforward single-column updates on `users`.

### Success Criteria:

#### Automated Verification:

- `php -l src/db.php`, `php -l src/http.php`, `php -l src/session.php`, `php -l src/auth.php` all report "No syntax errors detected"

#### Manual Verification:

- Against the seeded admin and a manually inserted test employee row, call `set_employee_rate()` twice with different values via a scratch PHP script and confirm `employee_rates` ends up with two rows (not one overwritten row), and `current_rate()` returns the latest one

---

## Phase 3: Auth endpoints

### Overview

Expose login, logout, and session-check as REST JSON endpoints, the foundation every later endpoint and the frontend depend on.

### Changes Required:

#### 1. Login

**File**: `public/api/login.php`

**Intent**: Single login entry point for both roles — there is no separate admin/employee login path.

**Contract**: `POST` only (`405` otherwise); JSON body `{username, password}`; on success calls `session_regenerate_id(true)` (see Critical Implementation Details), sets `$_SESSION['user'] = {id, username, role}`, returns `200 {username, role}`; on failure (via `verify_login()` returning `null`) returns `401 {"error": "invalid credentials"}` — identical message whether the password was wrong or the account is inactive.

#### 2. Logout

**File**: `public/api/logout.php`

**Intent**: End the session.

**Contract**: `POST` only; calls `session_unset()` then `session_destroy()`; returns `200 {}` regardless of prior login state.

#### 3. Session check

**File**: `public/api/me.php`

**Intent**: Lets the frontend ask "am I logged in, and as what role" on page load, driving client-side routing between the admin and employee shells.

**Contract**: `GET` only; calls `require_login()`; returns `200 {id, username, role}`.

### Success Criteria:

#### Automated Verification:

- `php -l` on `public/api/login.php`, `public/api/logout.php`, `public/api/me.php` all report "No syntax errors detected"
- With `php -S localhost:8000 -t public` running and the seeded admin available: `curl` sequence — `POST /api/login.php` with correct credentials returns `200`; `GET /api/me.php` (same cookie jar) returns `200` with the admin's role; `POST /api/logout.php` returns `200`; `GET /api/me.php` (same cookie jar) now returns `401`

#### Manual Verification:

- Log in as the seeded admin through `curl` or Postman, confirm a session cookie is set, confirm `me.php` reflects the correct role, confirm logout clears it

---

## Phase 4: Employee management endpoints

### Overview

Let the admin list and create employees, and let both admin and the employee themself read/update one employee record — this is where FR-001, FR-002, FR-010, and the FR-012 isolation guarantee are actually enforced.

### Changes Required:

#### 1. List and create

**File**: `public/api/employees.php`

**Intent**: Admin-only view of all employees (feeds a future per-employee work-log drill-down) and the account-creation path (FR-001).

**Contract**: `GET` → `require_role('admin')`; returns `200 [{id, username, active, current_hourly_rate}, ...]` for every `role = 'employee'` row, ordered by `username`. `POST` → `require_role('admin')`; body `{username, password, hourly_rate}`; `409` if username already exists, `400` if `hourly_rate <= 0`; otherwise calls `create_employee()` and returns `201 {id, username}`.

#### 2. Read and update one employee

**File**: `public/api/employee.php`

**Intent**: Self-view for the employee's own profile (FR-010) and the admin's update path (rename, activate/deactivate, change rate — FR-002) — and the endpoint where FR-012 isolation must hold.

**Contract**: Resource identified by `?id=` query param. `GET` → `require_login()`; if the caller is not `role = 'admin'` and `id` does not match the caller's own id, returns `403` (see Critical Implementation Details — not `404`); otherwise returns `200 {id, username, role, active, current_hourly_rate}`. `PATCH` → `require_role('admin')` only; body may include any non-empty subset of `{username, active, hourly_rate}` (`400` if body is empty); `username` present → `409` if taken by another user, else `rename_employee()`; `active` present → `set_employee_active()`; `hourly_rate` present → `400` if `<= 0`, else `set_employee_rate()` (insert, never overwrite); returns `200` with the resulting `{id, username, active, current_hourly_rate}`.

### Success Criteria:

#### Automated Verification:

- `php -l` on `public/api/employees.php` and `public/api/employee.php` both report "No syntax errors detected"
- With `php -S localhost:8000 -t public` running: as admin, `POST /api/employees.php` creates employee A; log in as employee A, `GET /api/employee.php?id=<A's id>` returns `200`; `GET /api/employee.php?id=<a different employee's id>` returns `403` (the FR-012 guardrail check)

#### Manual Verification:

- Admin deactivates an employee via `PATCH {active: false}`; that employee's subsequent `POST /api/login.php` with correct credentials now returns `401`
- Admin updates an employee's hourly rate twice via `PATCH {hourly_rate: ...}`; a direct `SELECT * FROM employee_rates WHERE user_id = ...` shows two rows, and `GET /api/employee.php?id=...` reflects only the latest value

---

## Phase 5: Frontend

### Overview

Minimal vanilla HTML/CSS/ES6 pages wired to the endpoints above: a login page, an admin employee-management page, and an employee own-profile page.

### Changes Required:

#### 1. Login page

**File**: `public/index.html`, `public/js/app.js`

**Intent**: Replace the placeholder with the single entry point for both roles — on load, check session state and either show the login form or redirect.

**Contract**: On page load, `app.js` calls `GET /api/me.php`; `200` with `role: 'admin'` redirects to `/admin/`, `200` with `role: 'employee'` redirects to `/employee/`, `401` renders the login form. Form submit calls `POST /api/login.php`; on success, redirects per the returned `role`; on `401`, shows an inline "invalid credentials" message without reloading the page.

#### 2. Admin employee-management page

**File**: `public/admin/index.html`, `public/admin/app.js`

**Intent**: Admin's view to create employees (FR-001), see all employees with current rate and active status, and update rate/active/username (FR-002).

**Contract**: On load, confirms `role: 'admin'` via `GET /api/me.php` (redirect to `/` otherwise), then `GET /api/employees.php` renders a table (username, active, current rate) with per-row controls for rate update, active toggle, and rename (each a `PATCH /api/employee.php?id=...`), plus a "new employee" form (`POST /api/employees.php`) and a logout button (`POST /api/logout.php` → redirect to `/`).

#### 3. Employee own-profile page

**File**: `public/employee/index.html`, `public/employee/app.js`

**Intent**: Employee's read-only view of their own username and current rate (FR-010); a placeholder shell that a future change will extend with Start/Stop and earnings.

**Contract**: On load, confirms `role: 'employee'` via `GET /api/me.php` (redirect to `/` otherwise), then `GET /api/employee.php?id=<own id>` renders username and current hourly rate read-only, plus a logout button. Includes a one-line HTML comment noting that hours/earnings/Start-Stop arrive in a later change.

#### 4. Shared styling

**File**: `public/css/style.css`

**Intent**: Replace the placeholder with minimal, mobile-usable styling for the login form, employee table, and buttons — the PRD's non-functional requirement that employees may clock in from a phone applies to this change's pages too.

**Contract**: Basic responsive layout (no fixed pixel widths that break under ~375px viewport width) for the three pages above.

### Success Criteria:

#### Manual Verification:

- Loading `/` with no session shows the login form; logging in as the seeded admin redirects to `/admin/` and the employee table renders
- Creating a new employee via the admin form makes it appear in the table with the correct rate and active status
- Deactivating an employee via the UI is reflected in the table, and that employee can no longer log in
- Logging in as an active, non-admin employee redirects to `/employee/` and shows only that employee's own username and rate — no way to reach another employee's data through the UI
- Updating an employee's hourly rate twice via the admin UI, then reloading that employee's own-profile page, shows only the latest rate
- Login form and employee profile page are usable at a ~375px-wide mobile viewport

---

## Testing Strategy

### Unit Tests:

No test runner exists in this stack (per `CLAUDE.md`) — `src/auth.php` functions are verified manually against a seeded test user (Phase 2 Manual Verification) rather than through an automated unit suite.

### Integration Tests:

The `curl`-against-`php -S` sequences in Phases 3 and 4's Automated Verification are the closest equivalent to integration tests available without adding tooling; they exercise login → session → role-gated access end to end.

### Manual Testing Steps:

1. Run the seed script, log in as admin, create an employee, confirm the employee appears in the admin list with the right rate.
2. Log in as that employee in a separate session (private browsing window), confirm only their own data is visible.
3. Attempt `GET /api/employee.php?id=<another-employee-id>` as that employee and confirm `403`.
4. Deactivate the employee as admin, confirm their next login attempt fails.
5. Update the employee's rate twice, confirm the employee's own view shows only the latest value and the database retains both history rows.

## Performance Considerations

Not a concern at this scale (`target_scale.users: small`, `qps: low` per `context/foundation/prd.md` frontmatter) — no caching or query optimization beyond the `idx_user_effective` index needed for the current-rate lookup.

## Migration Notes

Greenfield — no existing data to migrate. Migrations are numbered SQL files applied in order (`0001_`, `0002_`, ...) with no migration-runner tooling; this change doesn't introduce one, consistent with "no build step" in the locked stack.

## References

- Research: `context/changes/auth-and-users/research.md`
- PRD: `context/foundation/prd.md` (FR-001, FR-002, FR-006, FR-010, FR-012, Access Control)
- Tech stack: `context/foundation/tech-stack.md`
- Scaffold intent: `context/changes/bootstrap-verification/verification.md`

## Progress

> Convention: `- [ ]` pending, `- [x]` done. Append ` — <commit sha>` when a step lands. Do not rename step titles.

### Phase 1: Schema, config, and admin seed

#### Automated

- [x] 1.1 Migration SQL applies cleanly against local MySQL 8.0 — eccfe98
- [x] 1.2 Real seed file is git-ignored — eccfe98

#### Manual

- [x] 1.3 `DESCRIBE` confirms table structure matches intent — eccfe98
- [x] 1.4 Seeded admin row exists after running the seed script once — eccfe98

### Phase 2: Shared PHP helpers

#### Automated

- [x] 2.1 `php -l` passes on all four helper files — fdbef51

#### Manual

- [x] 2.2 Rate-history insert semantics verified against a test user (two rows, not one overwrite) — fdbef51

### Phase 3: Auth endpoints

#### Automated

- [x] 3.1 `php -l` passes on login/logout/me endpoints — e794afd
- [x] 3.2 curl sequence against `php -S` confirms login → me → logout → me (401) cycle — e794afd

#### Manual

- [x] 3.3 Manual login/logout confirms session cookie and role reflected correctly — e794afd

### Phase 4: Employee management endpoints

#### Automated

- [x] 4.1 `php -l` passes on employees/employee endpoints — c8cf986
- [x] 4.2 curl sequence confirms FR-012 isolation: own id 200, other id 403 — c8cf986

#### Manual

- [x] 4.3 Deactivated employee's login attempt returns 401 — c8cf986
- [x] 4.4 Two rate updates produce two history rows; current rate reflects the latest — c8cf986

### Phase 5: Frontend

#### Manual

- [x] 5.1 Login redirects correctly by role; admin table renders — 77f82f9
- [x] 5.2 New employee created via UI appears correctly in the table — 77f82f9
- [x] 5.3 Deactivation reflected in UI and blocks login — 77f82f9
- [x] 5.4 Employee view shows only own data, no path to another employee's data — 77f82f9
- [x] 5.5 Rate updates reflected correctly in employee's own view — 77f82f9
- [x] 5.6 Login and employee profile usable at ~375px viewport width — 77f82f9
