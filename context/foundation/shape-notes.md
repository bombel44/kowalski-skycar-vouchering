---
project: Kowalski Skycar Vouchering
context_type: greenfield
created: 2026-12-01
updated: 2026-12-01
checkpoint:
  current_phase: 8
  phases_completed: [1, 2, 3, 4, 5, 6, 7]
  gray_areas_resolved:
    - topic: pain category
      decision: missing capability — no prior time-tracking/payroll process exists
    - topic: insight
      decision: simplicity over generic tools — a purpose-built, two-role app is simpler and cheaper to run than an off-the-shelf time-tracking/payroll product
    - topic: primary persona scope
      decision: single car workshop, two internal roles — not a multi-tenant product for many workshops
    - topic: primary persona
      decision: Admin is the primary persona; Employee is the secondary persona
    - topic: login mechanism
      decision: username/password login for both roles; no public sign-up — admin creates employee accounts
    - topic: MVP timeline
      decision: 3 weeks of after-hours work is sufficient for the MVP flow; no scope-down needed
  frs_drafted: 12
  quality_check_status: accepted
timeline_budget:
  mvp_weeks: 3
  hard_deadline: null
  after_hours_only: true
product_type: web-app
target_scale:
  users: small
  qps: low
  data_volume: small
---

## Vision & Problem Statement

A car service workshop has no formal process today for tracking employee working hours or calculating payroll — there is no existing system, spreadsheet, or paper process this app replaces; it is the first process the workshop will have for this. Without it, the admin has no way to know how many hours each employee worked, at what rate, or what they're owed for a given day, week, or month.

The insight is that a purpose-built, two-role app (admin / employee) is simpler and cheaper to run for a single small workshop than adopting a generic time-tracking or payroll SaaS product — it does exactly the two jobs needed (clocking time, calculating earnings) and can run on hosting the workshop already has.

## User & Persona

**Primary persona: Admin.** Runs the car service workshop's payroll. Creates employee accounts, sets and updates each employee's hourly rate, and views daily work logs, total hours worked per day, and calculated daily/weekly/monthly earnings for all employees. Operates within a single workshop — not a multi-tenant product serving multiple workshops.

### Secondary persona: Employee (user role)

Logs in through a web browser and clicks Start/Stop to track work time. Has read-only access to their own daily hours worked, assigned hourly rate, and calculated earnings for the current day, week, and month. Can only view and track their own records — no visibility into other employees' data.

## Access Control

Two roles: **admin** and **user** (employee). Both log in with username/password; there is no public sign-up — admin accounts create employee accounts.

| Role | Capabilities |
|---|---|
| Admin | Create employee accounts; set and update each employee's hourly rate; view daily work logs, total hours per day, and calculated daily/weekly/monthly earnings for **all** employees |
| User (employee) | Start/Stop own work-time tracking; read-only view of own daily hours, own hourly rate, and own calculated earnings for the current day/week/month |

Employees can only view and track their own records — no cross-employee visibility. An unauthenticated request to any gated route must be rejected (redirected to login / 401 on API).

## Success Criteria

### Primary
- Admin creates an employee account and sets an hourly rate; employee logs in, clicks Start/Stop to record a work session; the system computes hours and earnings; employee sees their own day/week/month hours and earnings; admin sees daily logs and all employees' day/week/month earnings. End-to-end, this flow works.

### Secondary
- (none identified yet)

### Guardrails
- An employee must never be able to view another employee's hours, hourly rate, or earnings.
- Hours and earnings calculations must be correct — incorrect payroll numbers are worse than not having the app at all.

## User Stories

### US-01: Employee tracks a work session

- **Given** a logged-in employee who is not currently clocked in
- **When** they click Start, work, then click Stop
- **Then** the session is recorded and counted toward their daily/weekly/monthly hours and earnings

#### Acceptance Criteria
- Clicking Start while already clocked in does not create a duplicate/overlapping session
- Clicking Stop without an active session has no effect
- The employee can immediately see the updated daily hours/earnings after Stop

### US-02: Admin reviews payroll for all employees

- **Given** a logged-in admin
- **When** they open the work-logs view
- **Then** they see, for every employee, the daily work log, total hours per day, and calculated daily/weekly/monthly earnings

#### Acceptance Criteria
- Figures reflect each employee's currently assigned hourly rate
- An employee with no sessions in a period shows zero, not an error or missing row

## Functional Requirements

### Admin
- FR-001: Admin can create employee accounts. Priority: must-have
  > Socrates: Counter-argument considered: "accounts could be seeded directly in the DB instead of a UI feature." Resolution: kept as written; a small UI is still worth it since the admin will add employees over time, not just once at launch.
- FR-002: Admin can set and update an employee's hourly rate. Priority: must-have
  > Socrates: Counter-argument considered: "a plain overwrite could retroactively distort already-reported earnings for past periods." Resolution: kept as written for MVP; effective-dated rate history is deferred (see Open Questions).
- FR-003: Admin can view daily work logs for a selected employee. Priority: must-have
  > Socrates: Counter-argument considered: "viewing all employees' logs on one screen is more cluttered than drilling into one employee at a time." Resolution: revised — admin selects an employee first, then views that employee's daily log (was: all employees at once).
- FR-004: Admin can view total hours worked per day for all employees. Priority: must-have
  > Socrates: Counter-argument considered: "this could be a column on the per-employee log instead of a separate feature." Resolution: kept as written; a cross-employee daily-totals view is still useful as a payroll overview.
- FR-005: Admin can view calculated daily, weekly, and monthly earnings for all employees. Priority: must-have
  > Socrates: Counter-argument considered: "weekly/monthly could be deferred, or earnings need an explicit approve/lock step before being final." Resolution: kept as written; approval/lock workflow is out of scope for MVP.

### Employee
- FR-006: Employee can log in via web browser. Priority: must-have
  > Socrates: Counter-argument considered: "a passwordless magic-link login would avoid password-reset support burden." Resolution: kept as written — username/password login.
- FR-007: Employee can click Start to begin tracking work time. Priority: must-have
  > Socrates: Counter-argument considered: "no break/pause handling, and no guard against double clock-in across tabs/devices." Resolution: kept as written for MVP; breaks are just separate Start/Stop sessions, and double clock-in prevention is deferred (see Open Questions).
- FR-008: Employee can click Stop to end tracking work time. Priority: must-have
  > Socrates: Same counter-argument as FR-007 considered jointly. Resolution: kept as written.
- FR-009: Employee can view their own daily hours worked (read-only). Priority: must-have
  > Socrates: Counter-argument considered: "weekly/monthly could be deferred to v2, same as the admin side." Resolution: kept as written — day/week/month all included in MVP.
- FR-010: Employee can view their own assigned hourly rate (read-only). Priority: must-have
  > Socrates: Counter-argument considered: "the rate could be hidden from the employee, showing only computed earnings, to reduce sensitive-data exposure." Resolution: kept as written; the employee is the party being paid and should be able to verify the rate used.
- FR-011: Employee can view their own calculated earnings for current day, week, and month (read-only). Priority: must-have
  > Socrates: Counter-argument considered: "weekly/monthly could be deferred to v2." Resolution: kept as written.

### Access enforcement
- FR-012: Employee cannot view another employee's hours, hourly rate, or earnings. Priority: must-have
  > Socrates: Counter-argument considered: "this duplicates the Access Control section rather than being a distinct feature." Resolution: kept as a separate FR — makes the isolation guarantee explicit and testable rather than only implied by the access-control narrative.

## Open Questions

1. **Does a rate change apply retroactively or only going forward?** Raised during FR-002's Socratic round; deferred for MVP (plain overwrite). Owner: user. By: before implementation of FR-002.
2. **Should double clock-in (two overlapping Start sessions, e.g. across tabs/devices) be explicitly prevented?** Raised during FR-007/008's Socratic round; deferred for MVP. Owner: user. By: before implementation of FR-007/008.

## Business Logic

Earnings are derived by multiplying hours worked — computed from each employee's Start/Stop timestamp pairs — by that employee's currently assigned hourly rate, then aggregated into daily, weekly, and monthly totals.

The inputs are: the sequence of Start/Stop timestamps an employee records, and the hourly rate the admin has assigned. The output is a set of computed figures — hours worked and earnings — for a day, a week, and a month. The employee encounters this as their own read-only day/week/month totals; the admin encounters it as the same computed totals across all employees, alongside the raw daily logs.

## Non-Functional Requirements

- An employee sees the updated state (session started/stopped, totals recalculated) within a short, perceptible delay of clicking Start or Stop — not a page reload cycle that feels broken.
- The app is usable on the latest two major versions of mainstream desktop and mobile browsers, since employees may clock in from a phone.

## Non-Goals

- No multi-workshop / multi-tenant support — this app serves one car workshop only, not multiple independent businesses.
- No payroll approval/lock workflow — the app shows computed earnings; it does not implement a formal approve-and-lock process.
- No rate-history / effective-dating — a rate change overwrites the current rate; there is no historical record of what rate applied on a past date (relates to Open Question 1).
- No break/pause tracking beyond separate sessions — breaks are not a first-class concept; an employee just stops and starts a new session.

## Forward: tech-stack

The following stack is a firm requirement stated up front, not a downstream choice — captured here so `/10x-tech-stack-selector` and `/10x-bootstrapper` pick it up verbatim instead of re-deciding it:

- **Frontend:** pure vanilla HTML5, CSS3, and ES6 JavaScript using the fetch API — no frontend frameworks, no build tools.
- **Backend:** PHP 8 REST JSON endpoints, using PDO prepared statements and native PHP sessions (no external session/auth libraries).
- **Database:** MySQL 8.0 with utf8mb4 encoding.
- **Hosting:** home.pl shared hosting.
