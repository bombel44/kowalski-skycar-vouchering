# Auth and Users — Plan Brief

> Full plan: `context/changes/auth-and-users/plan.md`
> Research: `context/changes/auth-and-users/research.md`

## What & Why

Build the login and user/role-management foundation for Kowalski Skycar Vouchering: admin-created employee accounts, username/password login for both roles, and per-employee hourly-rate assignment. This is the first piece of application code in the repo — everything else (Start/Stop tracking, payroll views) depends on identity and access control existing first.

## Starting Point

Nothing is implemented. The repo has only a placeholder scaffold (`public/index.html`, empty `public/api/`, empty `src/`) and a DB-credential template (`config.example.php`) — no schema, no endpoints, no session handling.

## Desired End State

An admin logs in, creates employee accounts with a username/password/hourly rate, sees all employees with their current rate and active status, and can deactivate, rename, or update an employee's rate. An employee logs in and sees only their own username and current rate — never another employee's data, enforced at the API level (a direct request for someone else's record returns 403).

## Key Decisions Made

| Decision | Choice | Why (1 sentence) | Source |
| --- | --- | --- | --- |
| Rate change semantics (PRD Open Question 1) | Forward-only, via rate-history table | Protects already-reported past earnings from silently changing when a rate is updated | Plan |
| Employee onboarding | Admin sets the password directly at account creation | Matches a workshop with no email infrastructure to deliver a temp password or invite link | Plan |
| Account deactivation | Soft `active` flag, no hard delete | Preserves historical work/rate data for payroll integrity, matching the PRD guardrail | Plan |
| Session duration | PHP default session cookie (expires on browser close), no idle timeout | Zero extra code, relies entirely on native `$_SESSION` as the stack mandates | Plan |
| Failed-login handling | No lockout/rate-limiting for MVP | Matches a single small workshop's low attack surface; no public sign-up exists | Plan |
| Username rules | Plain unique username, admin-settable and renameable | Simplest option for a workshop with no company email addresses | Plan |

## Scope

**In scope:**
- `users` + `employee_rates` schema and a one-time admin seed script
- Shared PHP helpers: DB connection, JSON request/response, session/role checks, account/rate logic
- Endpoints: login, logout, session-check, employee list/create, employee read/update
- FR-012 isolation enforcement (403 on cross-employee access)
- Frontend: login page, admin employee-management page, employee own-profile page (username + current rate only)

**Out of scope:**
- Start/Stop time tracking, hours worked, earnings calculation/display (a future change)
- Browsing rate history (only the current rate is ever surfaced)
- Employee self-service password reset or change
- Login lockout, idle-timeout sessions, "remember me"
- Multiple admins / admin-creates-admin

## Architecture / Approach

Two new MySQL tables (`users`, `employee_rates`) accessed via raw PDO. Four shared PHP files under `src/` (`db.php`, `http.php`, `session.php`, `auth.php`) centralize connection handling, JSON I/O, and — critically — the login/role checks that every endpoint relies on for access control. Five REST JSON endpoints under `public/api/` (`login.php`, `logout.php`, `me.php`, `employees.php`, `employee.php`) are thin dispatch scripts built on those helpers. Three vanilla HTML/JS page groups (`public/index.html` login, `public/admin/`, `public/employee/`) consume the API via `fetch()`, with `me.php` driving client-side role routing.

## Phases at a Glance

| Phase | What it delivers | Key risk |
| --- | --- | --- |
| 1. Schema, config, admin seed | `users`/`employee_rates` tables, bootstrap for the first admin | A committed real password hash if the gitignore step is skipped |
| 2. Shared PHP helpers | DB/session/http/auth logic reused by every endpoint | Getting the current-rate "latest effective_from ≤ NOW()" query wrong silently breaks forward-only semantics |
| 3. Auth endpoints | login/logout/me | Session fixation if `session_regenerate_id()` is omitted |
| 4. Employee management endpoints | list/create/update, RBAC | The FR-012 isolation check (403 on cross-employee access) is the one guarantee that must not regress |
| 5. Frontend | login + admin + employee pages | Mobile usability (employees may clock in from a phone) |

**Prerequisites:** a local MySQL 8.0 instance and a filled-in `config.php` (copied from `config.example.php`); PHP 8 CLI available for `php -l` checks and the built-in dev server.
**Estimated effort:** ~5 phases, roughly a few focused sessions given the 3-week after-hours MVP budget.

## Open Risks & Assumptions

- Assumes a local MySQL 8.0 instance is available for development (the production host/port in `config.example.php` are home.pl-specific; local dev credentials aren't yet documented anywhere in the repo).
- Assumes PHP's built-in `php -S` dev server is an acceptable stand-in for a "real" server during automated verification, since no other local-serving setup exists yet.
- The admin-seed approach (manually generate a hash, paste into a gitignored SQL file, run once) is a deployment-time manual step, not a feature — if the workshop ever needs a second admin, the same manual process repeats.

## Success Criteria (Summary)

- Admin creates an employee account, sets their rate, and sees them in the employee list with correct current rate and active status.
- Employee logs in and sees only their own username and rate — a direct request for another employee's record returns 403.
- Deactivating an employee blocks their next login; updating their rate never overwrites history, only adds to it.
