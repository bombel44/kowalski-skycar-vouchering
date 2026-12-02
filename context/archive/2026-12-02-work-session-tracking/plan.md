# Work Session Tracking Implementation Plan

## Overview

Let an employee click Start to begin a work session and Stop to end it, with the system computing and immediately showing that employee's hours worked and earnings for today. This is the north star slice (S-01) of the "Time tracking and payroll calculation" roadmap milestone — the smallest end-to-end flow that proves the core Start/Stop → hours → earnings computation is correct.

## Current State Analysis

`auth-and-users` (archived) already delivers identity, roles, and forward-only hourly-rate history: `users` and `employee_rates` tables, `src/db.php`/`http.php`/`session.php`/`auth.php`, and 5 REST endpoints under `public/api/`. No work-session storage or hours/earnings computation exists yet. `public/employee/index.html:19` carries a placeholder HTML comment — "Hours worked, Start/Stop tracking, and earnings arrive in a later change" — marking exactly where this plan lands. The admin side (reviewing all employees' logs/earnings) is a separate roadmap slice (S-03), not this plan.

## Desired End State

An employee logs in, sees a Start button (or, if already clocked in, a Stop button plus "clocked in since HH:MM"), and sees their computed hours and earnings for today. Clicking Start begins a session; clicking Start again while already clocked in returns `409` and changes nothing. Clicking Stop ends the active session and the displayed hours/earnings update immediately; clicking Stop with no active session has no effect. A session that crosses midnight counts entirely toward the calendar day it ends on.

Verification: log in as a seeded employee, click Start, click Stop a few seconds later, confirm hours/earnings update without a page reload; attempt a second Start while already clocked in and confirm `409`; attempt Stop with no active session and confirm no change; manually insert a session crossing midnight and confirm its hours land entirely on the later day.

### Key Discoveries:

- `public/employee/index.html:19` — placeholder comment marks exactly where this feature lands.
- `src/auth.php:66-79` (`current_rate()`) — the exact precedent for the day-attribution-style computation this plan follows: anchor the query on a boundary condition, don't trust "most recently inserted."
- `public/api/login.php` / `logout.php` — the "verb-action endpoint" idiom (a dedicated file per action, not an action-param on a resource endpoint) this plan's `clock-in.php`/`clock-out.php` mirror.
- `public/employee/app.js:19-25` (`loadProfile()`) — already fetches `GET /api/employee.php?id=...` and renders two fields; this plan extends that same fetch/response rather than adding a second round-trip.
- Migration numbering: `0001`, `0002`, `0003(.example)` exist — next is `0004_create_work_sessions.sql`.

## What We're NOT Doing

- Admin-side review of sessions, daily logs, or cross-employee totals — that's roadmap slice S-03 (`admin-payroll-review`), not this plan.
- Employee's own week/month hours and earnings — that's roadmap slice S-02 (`employee-week-month-totals`); this plan only covers today.
- Preventing double clock-in across tabs/devices at the database level (a true concurrent race) — PRD Open Question 2 explicitly defers this; this plan's `409` check is a single-request guard (check-then-insert), not a DB-level constraint, matching the same TOCTOU character already accepted in `auth-and-users`' username-uniqueness check.
- Any cap, warning, or auto-close on a long-running/forgotten session — explicitly decided against for this MVP; a forgotten Stop simply keeps accruing hours until stopped.
- Break/pause tracking as a first-class concept — unchanged from the PRD's Non-Goals; a break is just a Stop followed by a new Start.

## Implementation Approach

Schema → helpers → endpoints → frontend, the same sequence `auth-and-users` established. Schema first because the day-attribution and "exactly one active session" invariants shape the table design. Shared `src/sessions.php` helpers next, mirroring `src/auth.php`'s pattern, so the 409/no-op/day-attribution rules live in one place rather than being reimplemented in each endpoint. Two new verb-action endpoints (`clock-in.php`, `clock-out.php`) mirror `login.php`/`logout.php` rather than a single action-param endpoint, for pattern consistency. `employee.php`'s existing `GET` response is extended in place — not a new endpoint — since the employee page already fetches it. Frontend last, once there's something real to call.

## Critical Implementation Details

**Day attribution and the "today" figure.** A session's hours count entirely toward the calendar day its `ended_at` falls on (interview decision) — never split across midnight. For a session that is still active (no `ended_at` yet), the "today" figure must still show accruing progress: treat the elapsed time from `started_at` to `NOW()` as provisionally belonging to today, since "now" is today by definition — this is the same anchor-on-a-boundary idiom as `current_rate()`'s `effective_from <= NOW()`, not a special case. Recompute this on each `GET`, not via polling or a ticking client-side timer (the NFR requires updates to feel tied to Start/Stop/reload, not a continuous live clock).

**"Active session" is an application-level invariant, not a DB constraint.** At most one `work_sessions` row per user should have `ended_at IS NULL` at a time, enforced by `clock-in.php` checking for an existing active session before inserting. This is a check-then-insert race under true concurrency (same character as the already-accepted username-uniqueness TOCTOU in `employees.php`), which is acceptable because PRD Open Question 2 explicitly defers double-clock-in prevention across tabs/devices for MVP.

## Phase 1: Schema

### Overview

Add the `work_sessions` table: one row per session, `ended_at` nullable while the session is active.

### Changes Required:

#### 1. Work-sessions table

**File**: `migrations/0004_create_work_sessions.sql`

**Intent**: Store each Start/Stop pair as one row, mirroring the insert-style precedent of `employee_rates` but mutable on exactly one field (`ended_at`) since a session has a real lifecycle (open → closed), unlike a rate assignment.

**Contract**:
```sql
CREATE TABLE work_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_user_started (user_id, started_at),
  INDEX idx_user_ended (user_id, ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

### Success Criteria:

#### Automated Verification:

- `mysql < migrations/0004_create_work_sessions.sql` applies cleanly against a local MySQL 8.0 instance with no errors

#### Manual Verification:

- `DESCRIBE work_sessions;` via a MySQL client shows the expected columns, types, and constraints

---

## Phase 2: Shared PHP helpers

### Overview

Centralize the start/stop/active-session/today's-totals logic in `src/sessions.php`, mirroring `src/auth.php`'s pattern, so `clock-in.php`/`clock-out.php`/`employee.php` stay thin dispatch scripts.

### Changes Required:

#### 1. Session business logic

**File**: `src/sessions.php`

**Intent**: Hold the start/stop/active-session/today's-computation logic so endpoint files stay thin, matching `src/auth.php`'s role for account/rate logic.

**Contract**:
- `function active_session(PDO $pdo, int $userId): ?array` — returns the `work_sessions` row with `user_id = ? AND ended_at IS NULL`, or `null` if none.
- `function start_session(PDO $pdo, int $userId): ?array` — if `active_session()` already returns non-null, returns `null` (caller translates to `409`); otherwise inserts a new row with `started_at = NOW()` and returns it.
- `function stop_session(PDO $pdo, int $userId): ?array` — if `active_session()` returns `null`, returns `null` (caller translates to a no-op `200`, matching the PRD's "Stop without an active session has no effect"); otherwise sets `ended_at = NOW()` on that row and returns the updated row.
- `function todays_summary(PDO $pdo, int $userId, ?float $hourlyRate): array` — returns `['hours_today' => float, 'earnings_today' => ?float, 'clocked_in_since' => ?string]`. `hours_today` sums, in hours: every closed session whose `ended_at` falls on today's calendar date, plus — if a session is currently active — the elapsed time from its `started_at` to `NOW()` (provisional, per Critical Implementation Details). `earnings_today` is `hours_today * $hourlyRate`, or `null` if `$hourlyRate` is `null`. `clocked_in_since` is the active session's `started_at` (`DATETIME` string) or `null`.

### Success Criteria:

#### Automated Verification:

- `php -l src/sessions.php` reports "No syntax errors detected"

#### Manual Verification:

- Against a seeded test employee, calling `start_session()` then `stop_session()` via a scratch PHP script confirms exactly one `work_sessions` row is created and its `ended_at` is set; calling `start_session()` twice in a row (without stopping) confirms the second call returns `null`
- Manually inserting a closed session with `started_at`/`ended_at` straddling midnight (e.g. 23:50 → 00:20) and calling `todays_summary()` for both the start-day's date and the end-day's date confirms the full duration is attributed only to the end day

---

## Phase 3: API endpoints

### Overview

Expose clock-in/clock-out as REST JSON endpoints, and extend the existing employee profile endpoint with today's computed totals.

### Changes Required:

#### 1. Clock in

**File**: `public/api/clock-in.php`

**Intent**: Start a work session for the calling user, mirroring `login.php`'s shape as a single-purpose verb-action endpoint.

**Contract**: `POST` only (`405` otherwise); `require_login()`; calls `start_session()` for the caller's own id; on success returns `201 {started_at}`; if already clocked in (`start_session()` returned `null`), returns `409 {"error": "already clocked in"}`.

#### 2. Clock out

**File**: `public/api/clock-out.php`

**Intent**: End the calling user's active work session, mirroring `logout.php`'s shape.

**Contract**: `POST` only; `require_login()`; calls `stop_session()` for the caller's own id; returns `200 {ended_at}` on success or `200 {}` if there was no active session (no-op, per PRD AC — not an error).

#### 3. Extend employee profile response

**File**: `public/api/employee.php`

**Intent**: Surface today's hours, earnings, and clocked-in status on the same resource the employee page already fetches, rather than adding a second endpoint/round-trip.

**Contract**: The existing `GET` response gains three fields — `hours_today`, `earnings_today`, `clocked_in_since` — computed via `todays_summary()` using the same `current_rate()` value already fetched for `current_hourly_rate`. Applies to both the self-view and the admin-viewing-an-employee case, since the resource shape should not depend on caller role.

### Success Criteria:

#### Automated Verification:

- `php -l` on `clock-in.php`, `clock-out.php`, and `employee.php` all report "No syntax errors detected"
- With `php -S localhost:8000 -t public` running and a seeded employee logged in: `POST /api/clock-in.php` returns `201`; a second `POST /api/clock-in.php` returns `409`; `GET /api/employee.php?id=<own id>` shows a non-null `clocked_in_since` and a positive `hours_today`; `POST /api/clock-out.php` returns `200`; a second `POST /api/clock-out.php` returns `200 {}` (no-op); `GET /api/employee.php?id=<own id>` now shows `clocked_in_since: null` and `hours_today` reflecting the completed session

#### Manual Verification:

- The same curl sequence confirms `earnings_today` equals `hours_today * current_hourly_rate` for the test employee's assigned rate

---

## Phase 4: Frontend

### Overview

Let the employee actually use Start/Stop and see today's figures, replacing the placeholder comment on the employee profile page.

### Changes Required:

#### 1. Employee profile page

**File**: `public/employee/index.html`, `public/employee/app.js`

**Intent**: Replace the placeholder with working Start/Stop controls and a live (per-fetch) display of today's hours and earnings (FR-007, FR-008, FR-009, FR-011, US-01).

**Contract**: On load (and after every Start/Stop action), `loadProfile()` renders `hours_today`, `earnings_today`, and — if `clocked_in_since` is non-null — a "clocked in since HH:MM" indicator, and toggles between a visible Start button and a visible Stop button accordingly (never both). Start calls `POST /api/clock-in.php`; on `409`, re-fetches the profile and shows the already-clocked-in state without treating it as an error banner (the UI simply reflects reality — re-render, no error message). Stop calls `POST /api/clock-out.php`, then re-fetches the profile. Both actions re-render synchronously after their fetch completes — no polling, no client-side ticking timer, per Critical Implementation Details.

### Success Criteria:

#### Manual Verification:

- Logging in as an employee shows a Start button when not clocked in
- Clicking Start swaps to a Stop button and shows "clocked in since HH:MM"
- Clicking Stop after a few seconds swaps back to Start and updates today's hours/earnings without a page reload
- Reloading the page while clocked in still shows the Stop button and the correct clocked-in-since time
- Usable at a ~375px-wide mobile viewport, consistent with the existing page's responsive styling

---

## Testing Strategy

### Unit Tests:

No test runner exists in this stack — `src/sessions.php` functions are verified manually against a seeded test user (Phase 2 Manual Verification), same as `src/auth.php` was in `auth-and-users`.

### Integration Tests:

The `curl`-against-`php -S` sequence in Phase 3's Automated Verification is the closest equivalent to an integration test available without adding tooling.

### Manual Testing Steps:

1. Log in as a seeded employee, click Start, wait a few seconds, click Stop; confirm hours/earnings update without a page reload.
2. Attempt Start again while already clocked in (e.g. a second browser tab); confirm `409` and that no extra session row is created.
3. Attempt Stop with no active session; confirm `200 {}` and no change to stored data.
4. Manually insert a `work_sessions` row with `started_at`/`ended_at` crossing midnight; confirm its hours appear only on the end day's `hours_today`, not the start day's.
5. Reload the employee page while clocked in; confirm the Stop button and clocked-in-since time persist correctly.

## Performance Considerations

Not a concern at this scale (`target_scale.users: small`, `qps: low`) — `todays_summary()` scans a handful of rows per user per day; no caching or query optimization needed beyond the two indexes in Phase 1.

## Migration Notes

Additive only — a new table, no changes to existing tables. No existing data to migrate.

## References

- Roadmap: `context/foundation/roadmap.md` (S-01)
- PRD: `context/foundation/prd.md` (US-01, FR-007, FR-008, FR-009, FR-011)
- Prior implementation: `context/archive/2026-12-01-auth-and-users/plan.md`

## Progress

> Convention: `- [ ]` pending, `- [x]` done. Append ` — <commit sha>` when a step lands. Do not rename step titles.

### Phase 1: Schema

#### Automated

- [x] 1.1 Migration SQL applies cleanly against local MySQL 8.0 — 6fef6e5

#### Manual

- [x] 1.2 `DESCRIBE` confirms table structure matches intent — 6fef6e5

### Phase 2: Shared PHP helpers

#### Automated

- [x] 2.1 `php -l` passes on src/sessions.php — b7e0734

#### Manual

- [x] 2.2 start_session()/stop_session() semantics verified against a test user (single row created, second start_session() returns null) — b7e0734
- [x] 2.3 Midnight-crossing session attributes hours only to the end day — b7e0734

### Phase 3: API endpoints

#### Automated

- [x] 3.1 `php -l` passes on clock-in.php, clock-out.php, employee.php — 30ea289
- [x] 3.2 curl sequence confirms clock-in (201) → double clock-in (409) → employee.php reflects clocked_in_since/hours_today → clock-out (200) → double clock-out (200 no-op) → employee.php reflects cleared state — 30ea289

#### Manual

- [x] 3.3 earnings_today equals hours_today * current_hourly_rate via the same curl sequence — 30ea289

### Phase 4: Frontend

#### Manual

- [x] 4.1 Start button shown when not clocked in — ab17d9a
- [x] 4.2 Clicking Start swaps to Stop and shows clocked-in-since time — ab17d9a
- [x] 4.3 Clicking Stop swaps back to Start and updates hours/earnings without reload — ab17d9a
- [x] 4.4 Reloading while clocked in preserves Stop button and correct clocked-in-since time — ab17d9a
- [x] 4.5 Usable at ~375px viewport width — ab17d9a
