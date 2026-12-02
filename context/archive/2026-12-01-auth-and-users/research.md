---
date: 2026-12-01T20:19:55+01:00
researcher: Claude Code
git_commit: 7b988135ab4c2134e350e495437cba7742c2ba23
branch: main
repository: kowalski-skycar-vouchering
topic: "Auth and users — grounding for login, roles, and employee-account management"
tags: [research, codebase, auth, users, access-control, php]
status: complete
last_updated: 2026-12-01
last_updated_by: Claude Code
---

# Research: Auth and users — grounding for login, roles, and employee-account management

## Research Question

The `auth-and-users` change has no explicit research question or notes (`change.md` Notes section is empty, only the hint comment). The title was humanized from the change-id. Scope was derived from the change-id itself plus the PRD: what exists today, what the PRD requires, and what's undecided for the slice of functionality covering (a) username/password login for both roles, (b) admin-created employee accounts, and (c) per-employee hourly-rate assignment — i.e. FR-001, FR-002, FR-006, FR-012, and the Access Control section of `context/foundation/prd.md`.

## Summary

No authentication or user-management code exists in this repository at the inspected commit (`7b98813`) — only a placeholder scaffold (`public/index.html`, `public/css/style.css`, `public/js/app.js`, empty `public/api/.gitkeep`, empty `src/.gitkeep`) and a DB-credential template (`config.example.php`). There is no `config.php`, no schema/migration file, no composer.json, and no existing endpoint of any kind. Everything needed for auth-and-users — DB schema, session/password-hashing helpers, REST endpoints, and frontend login UI — has to be designed from scratch; nothing can be inferred by reading existing code.

The PRD (`context/foundation/prd.md`) and tech-stack decision (`context/foundation/tech-stack.md`) are explicit and locked on the approach: two roles (admin, user/employee), username/password login via `password_hash`/`password_verify`, native PHP `$_SESSION` (no framework auth layer, no Composer packages), admin-only employee creation (no public sign-up), and strict per-employee data isolation. One PRD open question (rate retroactivity, tied to FR-002) is explicitly unresolved and falls inside this change's scope — it should be surfaced to the user before planning FR-002's implementation, not decided silently. A second open question (double clock-in) belongs to a different change (Start/Stop tracking), not this one.

## Detailed Findings

### Current repository state (nothing implemented yet)

- `public/index.html` is a static placeholder page stating "login, Start/Stop tracking, and payroll views are not implemented yet" ([public/index.html:10](public/index.html)).
- `public/css/style.css` and `public/js/app.js` are empty placeholders (single comment line each) — no login form, no fetch() calls, no client-side session/state handling exists.
- `public/api/.gitkeep` — the directory reserved for REST JSON endpoints is empty; no login/logout/employee-management endpoint exists.
- `src/.gitkeep` — the directory reserved for shared PHP includes (outside the web root) is empty; no DB-connection helper, no session/auth helper, no PDO wrapper exists.
- `config.example.php` defines the DB-credential template shape (`db.host`, `db.port`, `db.name`, `db.user`, `db.password`, `db.charset: utf8mb4`) ([config.example.php:1-13](config.example.php)) but `config.php` itself does not exist in the working tree — it's gitignored and must be created locally/on-host, not committed.
- No `.sql` schema file, no migrations directory, and no `users`/`employees` table definition exists anywhere in the repo.
- `.gitignore` confirms `config.php`, `.env*`, `*.local.php` are excluded from version control ([.gitignore:1-5](.gitignore)) — consistent with "never commit real credentials" in `config.example.php`.

### What `context/changes/bootstrap-verification/verification.md` establishes about intended layout

- `src/.gitkeep` is explicitly reserved for "shared PHP includes (DB connection, session/auth helpers), outside the web root" — i.e. the scaffold author's intent is that auth/session helper code lives under `src/`, not `public/`.
- `public/api/.gitkeep` is reserved for "REST JSON endpoints" — i.e. login/logout/employee endpoints are expected to live under `public/api/`.
- This is a naming/placement *intent* recorded during bootstrap, not an enforced convention — no framework exists to enforce it, so the plan should state the exact file names and request/response shapes explicitly (per CLAUDE.md's "be deliberate and consistent" guidance).
- No application features were implemented during bootstrap "explicitly out of scope for this run per user instruction" — confirms the current emptiness is expected, not a gap to investigate further.

### PRD requirements in scope for this change

From `context/foundation/prd.md`:

- FR-001 (must-have): Admin can create employee accounts ([prd.md:70-71](context/foundation/prd.md)).
- FR-002 (must-have): Admin can set and update an employee's hourly rate ([prd.md:72-73](context/foundation/prd.md)). Socratic note flags that a plain overwrite could retroactively distort past-period earnings; resolution for MVP is "kept as written" (plain overwrite), with the retroactivity question deferred to Open Questions.
- FR-006 (must-have): Employee can log in via web browser, username/password (not magic-link) ([prd.md:82-83](context/foundation/prd.md)).
- FR-012 (must-have): Employee cannot view another employee's hours, hourly rate, or earnings — recorded as a distinct, testable FR separate from the Access Control narrative ([prd.md:96-97](context/foundation/prd.md)).
- Access Control section: two roles (admin, user/employee); both log in with username/password; no public sign-up — admin accounts create employee accounts; unauthenticated access to any role-gated page is denied and routed back to login ([prd.md:110-119](context/foundation/prd.md)).
- Non-goal: "No rate-history / effective-dating — a rate change overwrites the current rate; there is no historical record of what rate applied on a past date" ([prd.md:125](context/foundation/prd.md)) — this is the PRD's current default, but it is explicitly tied to the still-open Question 1 below, not a closed decision.

FR-007/008/009/010/011 (Start/Stop tracking, own-data read views) touch the `users` table (rate display, role-based read access) but the Start/Stop session-tracking mechanics themselves are a separate change's concern, not this one.

### Open questions directly relevant to this change

From `context/foundation/prd.md:128-131` (identical text in `shape-notes.md:127-130`):

1. **Rate retroactivity** — "Does a rate change apply retroactively or only going forward?" Raised during FR-002's Socratic round, owner is the user, due "before implementation of FR-002." This is squarely inside auth-and-users' scope (FR-002 is an admin/user-management requirement) and is still unresolved — CLAUDE.md's "Known open decisions" section repeats this as decision 1, confirming it has not been resolved elsewhere in the repo since the PRD was written. **This should be raised to the user during planning, not resolved silently**, per CLAUDE.md's explicit instruction.
2. **Double clock-in prevention** — tied to FR-007/008 (Start/Stop), not to FR-001/002/006. Not in scope for auth-and-users; noted here only so planning doesn't accidentally fold it in.

### Tech-stack constraints that bound the design space

From `context/foundation/tech-stack.md:31`: "Authentication is in scope (admin-created accounts, salted password hashes, native `$_SESSION`-based login) and is covered by PHP's built-in `password_hash`/`password_verify` and session functions, no framework module needed." This confirms the hashing/session mechanism is already decided (not an open design choice for the plan to revisit) — only the surrounding schema, endpoint shapes, and session-cookie parameters (lifetime, `secure`/`httponly`/`samesite` flags) remain undecided and unaddressed anywhere in the repo.

From `CLAUDE.md`: no Composer, no framework, raw PDO with prepared statements, REST JSON endpoints, native `$_SESSION`. No ORM — the `users` table and any query against it must be hand-written SQL via PDO.

## Code References

- `public/index.html:10` - placeholder text confirming no login/tracking/payroll UI exists yet
- `public/api/.gitkeep` - empty; reserved location for REST endpoints (per bootstrap verification)
- `src/.gitkeep` - empty; reserved location for DB/session/auth helpers (per bootstrap verification)
- `config.example.php:1-13` - DB credential shape (host `mysql8`, port `3380`, utf8mb4); `config.php` itself does not exist in the tree
- `.gitignore:1-5` - confirms `config.php`/`.env*` are excluded from commits

## Architecture Insights

- There is no existing convention to follow or break with — this change effectively sets the first precedent for endpoint naming, request/response JSON shape, and PHP file organization under `public/api/` and `src/`. Whatever the plan picks here will likely be copied by later changes (Start/Stop tracking, payroll views), so the plan should state the convention explicitly rather than leave it implicit.
- Session/auth helpers are intended to live under `src/` (outside the web root, per bootstrap verification), separate from the web-exposed `public/api/` endpoint scripts that would `require` them.

## Historical Context (from prior changes)

- `context/changes/bootstrap-verification/verification.md` — records the scaffold decisions above (directory intent, "no application features implemented," DB config template). No other change folder exists yet; `context/archive/` contains only its own `README.md` (no archived changes).

## Related Research

- None — this is the first research artifact in the repository (`context/changes/bootstrap-verification/` has no `research.md`; it's a verification-only folder from a different skill).

## Open Questions

- Rate retroactivity (PRD Open Question 1 / CLAUDE.md decision 1) is unresolved and sits inside this change's scope (FR-002) — needs a decision from the user before planning the hourly-rate-update endpoint's semantics.
- Session-cookie parameters (lifetime, `secure`/`httponly`/`samesite`, PHP session storage path on home.pl shared hosting) are not specified anywhere in the repo and will need to be decided during planning, not just "use `$_SESSION`."
- Exact `users` table schema (columns for role, hourly rate, password hash, timestamps) does not exist yet and is a planning decision, not a research gap — no prior art to reconcile against.
