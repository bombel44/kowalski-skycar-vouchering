---
date: 2026-12-02T01:15:00+01:00
researcher: Claude (claude-sonnet-5)
git_commit: 9a7fff5abed3d51f225383753d7315dd3e213c76
branch: main
repository: kowalski-skycar-vouchering
topic: "Work session tracking (S-01): what exists, what's missing, and how Start/Stop should be shaped"
tags: [research, codebase, sessions, start-stop, aggregation, schema]
status: complete
last_updated: 2026-12-02
last_updated_by: Claude (claude-sonnet-5)
note: >
  Reconstructed retroactively during a certification audit. This change
  (`work-session-tracking`) was originally planned via /10x-new-plan,
  which goes straight from change.md to plan.md and does not produce a
  research.md. This document was written after the fact, from the
  archived plan.md's own "Current State Analysis"/"Key Discoveries"
  sections, the prior archived change (auth-and-users), the PRD, and the
  roadmap — reconstructing what a research pass would have found at the
  time, not a live re-run of /10x-research against that historical
  commit. Treat it as a faithful backfill, not an original research
  artifact.
---

# Research: Work session tracking (S-01)

**Date**: 2026-12-02T01:15:00+01:00
**Researcher**: Claude (claude-sonnet-5)
**Git Commit**: 9a7fff5abed3d51f225383753d7315dd3e213c76
**Branch**: main
**Repository**: kowalski-skycar-vouchering

## Research Question

Roadmap slice S-01 (`work-session-tracking`, PRD refs US-01/FR-007/FR-008/FR-009/FR-011) needs an implementation plan. Before planning: what does `auth-and-users` already deliver that this change can build on, what's genuinely missing for Start/Stop tracking and today's hours/earnings, what prior decisions/constraints from the PRD and roadmap bear on it, and what's the right shape for the work-session table, the active-session invariant, and the day-attribution rule for a session that crosses midnight?

## Summary

`auth-and-users` (archived at commit `9a7fff5`) delivers identity, roles, and forward-only hourly-rate history — the `users` and `employee_rates` tables, `src/db.php`/`http.php`/`session.php`/`auth.php`, and 5 REST endpoints under `public/api/` (`login.php`, `logout.php`, `me.php`, `employees.php`, `employee.php`). No work-session storage and no hours/earnings computation exist yet — grepping `src/`, `public/`, `migrations/` for `work_session`, `clock`, `start_session` returns zero matches. `public/employee/index.html:19` carries a placeholder HTML comment — "Hours worked, Start/Stop tracking, and earnings arrive in a later change" — marking exactly where this feature lands, and `public/employee/app.js`'s `loadProfile()` already fetches `GET /api/employee.php?id=...` and renders two fields (username, current rate), so the natural extension point is that same fetch/response rather than a new round-trip.

The codebase already has a precedent for "value as of a point in time": `current_rate()` (`src/auth.php:66-79`) anchors its query on `effective_from <= NOW()` rather than trusting "most recently inserted." This change's active-session lookup and day-attribution logic should follow the same anchor-on-a-boundary idiom. PRD Open Question 2 (double clock-in across tabs/devices) is explicitly deferred for MVP — the active-session guard here should be a single-request check-then-insert (mirroring the already-accepted username-uniqueness TOCTOU in `employees.php`), not a DB-level constraint.

## Detailed Findings

### Existing reusable backend layer (from `auth-and-users`)

- `src/db.php:6-31` — `get_pdo()`: lazy singleton PDO connection built from `config.php`, `ATTR_ERRMODE => ERRMODE_EXCEPTION`, `ATTR_EMULATE_PREPARES => false`. Every new endpoint should call this rather than opening its own connection.
- `src/http.php` — `json_response(array $data, int $status = 200): void` and `json_input(): array`, the uniform request/response helpers every endpoint already uses.
- `src/session.php:9-43` — `start_app_session()` (httponly + SameSite=Lax cookie params), `current_user(): ?array`, `require_login(): array` (401 on no session), `require_role(string $role): array` (403 on role mismatch). These are the existing authz guards; new endpoints should reuse them rather than reimplementing session checks.
- `src/auth.php:66-79` — `current_rate(PDO $pdo, int $userId): ?float` — the exact precedent for anchoring a "value as of now" query on a boundary condition (`effective_from <= NOW()`, `ORDER BY ... DESC LIMIT 1`) instead of "most recent row by insert order." This change's active-session and day-attribution logic should follow the same idiom.
- `public/api/login.php` / `logout.php` — the established "verb-action endpoint" idiom: a dedicated file per action, not an action param on a resource endpoint. This change's `clock-in.php`/`clock-out.php` should mirror that shape.
- `public/api/employees.php:27-...` username-uniqueness check — a check-then-insert pattern with the same TOCTOU character this change's active-session guard will have; already accepted for MVP at this app's declared scale.

### Existing frontend extension point

- `public/employee/index.html:19` — placeholder HTML comment marking exactly where Start/Stop and today's figures land.
- `public/employee/app.js:19-25` (`loadProfile()`) — fetches `GET /api/employee.php?id=...` and renders `username` and `current_hourly_rate`. Extending this same response (rather than adding a second endpoint) avoids an extra round-trip on page load.
- `public/employee/app.js` has no polling or client-side ticking timer anywhere today — any "today's hours" display this change adds should stay consistent with that (re-render on fetch, not a live clock), matching the PRD's NFR framing of updates as tied to user actions/reloads.

### Schema and migration numbering

- `migrations/0001_create_users.sql`, `0002_create_employee_rates.sql`, `0003_seed_admin.sql.example` exist. Next free migration number is `0004`.
- `employee_rates` (from `auth-and-users`) is insert-only history, never mutated — the precedent for "append, don't overwrite" when a row has a real history. A work-session row is different in character: it has an open→closed lifecycle (`started_at` set on create, `ended_at` set later on Stop), so it needs exactly one mutable field rather than being purely insert-only like `employee_rates`.

## Code References

- `src/auth.php:66-79` — `current_rate()`, the anchor-on-a-boundary idiom this change's active-session/day-attribution logic should reuse
- `src/session.php:9-43` — `require_login()`/`require_role()`, the existing authz guards
- `src/http.php` — `json_response()`/`json_input()`, the uniform endpoint I/O helpers
- `public/api/login.php`, `public/api/logout.php` — the verb-action endpoint idiom `clock-in.php`/`clock-out.php` should mirror
- `public/api/employees.php` — existing check-then-insert TOCTOU precedent for the username-uniqueness guard, same character as the active-session guard this change needs
- `public/employee/index.html:19`, `public/employee/app.js:19-25` — the exact placeholder and fetch/response this change extends

## Architecture Insights

- The codebase's established idiom for "is X true right now" is a boundary-anchored query (`effective_from <= NOW()`), not trusting insertion order. The active-session check (`ended_at IS NULL`) and day-attribution (bucket by `ended_at`'s calendar date) should follow the same spirit: anchor on an explicit condition, not an implicit ordering assumption.
- Every admin-or-login-gated endpoint so far uses `require_login()`/`require_role()` from `src/session.php` and responds via `json_response()`. New endpoints should follow both conventions for consistency.
- `auth-and-users` already accepted a check-then-insert TOCTOU for username uniqueness under concurrent requests, given this app's declared small-scale/low-qps profile. The active-session guard for Start/Stop has the identical risk profile and the same acceptance rationale applies — it does not need a stronger (DB-level) guarantee for this MVP.

## Historical Context (from prior changes)

- `context/archive/2026-12-01-auth-and-users/plan.md` — establishes the schema → helpers → endpoints → frontend sequencing this change follows, and the only existing tables (`users`, `employee_rates`) and endpoints this change builds on top of.
- `context/foundation/roadmap.md` S-01 entry (Risk, verbatim): "This is the single biggest correctness risk in the product — the PRD's own guardrail says incorrect payroll numbers are worse than no app at all. Sequencing it first, alone, means any error in the hours/earnings math surfaces before S-02/S-03 build more logic on top of it." This is why S-01 is sequenced first and alone, with no other feature work bundled in.
- PRD Open Question 2 (`context/foundation/prd.md:131`): "Should double clock-in (two overlapping Start sessions, e.g. across tabs/devices) be explicitly prevented?" — raised during FR-007/008's Socratic round, explicitly deferred for MVP, owner: user. This change's plan must not resolve it silently; the single-request check-then-insert guard it ships is a stopgap, not a resolution.

## Related Research

- None — this is the first slice of the "Time tracking and payroll calculation" roadmap milestone (M-1); there is no preceding research document for this feature area to build on.

## Open Questions

- **Day attribution for a session crossing midnight.** Neither the PRD nor `auth-and-users` states whether a session's hours attach to the day it started or the day it ended. This needs a decision in planning — not answerable from existing code or docs. (The archived plan resolved this as "entirely to the end day," per its own Critical Implementation Details section, but that resolution happened during planning, not in this research.)
- **Double clock-in prevention (PRD Open Question 2)** remains unresolved and explicitly out of scope for this change per the PRD. The plan should implement only the single-request guard needed for FR-007/008's stated acceptance criteria and must not silently decide the broader cross-tab/cross-device question.
- **"Today" for an in-progress (unclosed) session.** FR-009/FR-011 require showing today's hours/earnings, but an active session has no `ended_at` yet. Whether the UI should show provisional, continuously-accruing hours for an open session, and how that should be computed/refreshed, is a design decision for the plan, not settled by existing code.
