---
bootstrapped_at: 2026-12-01T19:13:05Z
starter_id: custom
starter_name: "Vanilla PHP 8 (no framework) + Vanilla HTML/CSS/ES6 JS"
project_name: kowalski-skycar-vouchering
language_family: php
package_manager: none (dependency-free, no Composer)
cwd_strategy: manual
bootstrapper_confidence: best-effort
phase_3_status: ok
audit_command: "null"
---

## Hand-off

```yaml
starter_id: custom
custom_starter:
  name: "Vanilla PHP 8 (no framework) + Vanilla HTML/CSS/ES6 JS"
  docs_url: "https://www.php.net/manual/en/"
project_name: kowalski-skycar-vouchering
hints:
  language_family: php
  team_size: solo
  deployment_target: home-pl-shared-hosting
  ci_provider: github-actions
  ci_default_flow: auto-deploy-on-merge
  bootstrapper_confidence: best-effort
  path_taken: custom
  quality_override: true
  self_check_answers:
    typed: true
    from_official_starter: false
    conventions: false
    docs_current: true
    can_judge_agent: false
  has_auth: true
  has_payments: false
  has_realtime: false
  has_ai: false
  has_background_jobs: false
```

**Why this stack** (verbatim from the hand-off body): The brief was explicit, not a soft preference: PHP 8 REST JSON endpoints with raw PDO prepared statements and native PHP sessions, a vanilla HTML5/CSS3/ES6-JS frontend using fetch() with no frameworks or build tools, MySQL 8.0 (utf8mb4) on home.pl shared hosting. The registry's vetted default for a PHP web app is Laravel, but Laravel's Eloquent ORM, Blade templates, and framework sessions would directly contradict the stated requirement, so this is recorded as an off-registry pick rather than steering toward the vetted card. Backend stays fully dependency-free — no Composer — matching "zero frameworks or build tools" literally. Authentication is in scope (admin-created accounts, salted password hashes, native `$_SESSION`-based login) and is covered by PHP's built-in `password_hash`/`password_verify` and session functions, no framework module needed. This stack fails two of the four agent-friendly gates (no enforced conventions without a framework; JS side is untyped) — a known, deliberately accepted trade-off, not an oversight; compensating conventions belong in this project's CLAUDE.md/AGENTS.md. Deployment is home.pl shared hosting via FTP/cPanel upload; CI runs on GitHub Actions with auto-deploy on merge to main.

## Pre-scaffold verification

| Signal             | Value                              | Severity | Notes                              |
| ------------------- | ----------------------------------- | -------- | ----------------------------------- |
| npm package        | not run                            | n/a      | `starter_id: custom`, language_family is `php`, not `js` |
| GitHub repo        | not run                            | n/a      | `custom_starter.docs_url` (`https://www.php.net/manual/en/`) is not a GitHub URL — no recency signal available |

## Scaffold log

**Resolved invocation**: none — no official generator exists for a framework-free PHP + vanilla-JS stack. Per user instruction, the minimal project structure was authored directly rather than via a generator CLI.
**Strategy**: manual
**Exit code**: n/a (no CLI invoked)
**Files created**:
- `public/index.html` — placeholder landing page
- `public/css/style.css` — empty placeholder stylesheet
- `public/js/app.js` — empty placeholder script
- `public/api/.gitkeep` — reserved for REST JSON endpoints (none implemented yet, per user instruction)
- `src/.gitkeep` — reserved for shared PHP includes (DB connection, session/auth helpers), outside the web root
- `config.example.php` — DB credential template (host `mysql8`, port `3380`, `utf8mb4`), to be copied to `config.php` (already gitignored)

**Conflicts (.scaffold siblings)**: none — `public/`, `src/`, and `config.example.php` were all new paths. `CLAUDE.md` already existed with correct project/stack context (written during a prior `/init` run) and was left untouched rather than treated as a scaffold conflict, since no generator ran to produce a competing version.
**.gitignore handling**: absent in scaffold — a project-specific `.gitignore` already existed in cwd (already ignores `config.php`, `.env*`, `/vendor/`, IDE files); not modified.
**.bootstrap-scaffold cleanup**: n/a — no temp directory was used (manual strategy, no CLI).

No application features (login, Start/Stop tracking, payroll calculation endpoints) were implemented — explicitly out of scope for this run per user instruction.

## Post-scaffold audit

**Tool**: skipped — no built-in audit tool for php
**Recommended external tool**: Roave's `security-advisories` Composer plugin, or `local-php-security-checker`. (Note: this project is intentionally Composer-free, so either option would need to be run as a standalone CLI rather than wired into a `composer.json`.)

## Hints recorded but not acted on

| Hint                       | Value                              |
| --------------------------- | ----------------------------------- |
| bootstrapper_confidence    | best-effort                        |
| quality_override           | true                                |
| path_taken                 | custom                             |
| self_check_answers         | typed: true, from_official_starter: false, conventions: false, docs_current: true, can_judge_agent: false |
| team_size                  | solo                                |
| deployment_target          | home-pl-shared-hosting              |
| ci_provider                | github-actions                      |
| ci_default_flow            | auto-deploy-on-merge                |
| has_auth                   | true                                 |
| has_payments                | false                                |
| has_realtime                | false                                |
| has_ai                      | false                                |
| has_background_jobs        | false                                |

## Next steps

Next: a future skill will set up agent context (CLAUDE.md, AGENTS.md). For now, your project is scaffolded and verified — happy hacking.

Useful manual steps in the meantime:
- `git init` (if you have not already) to start your own repo history.
- Copy `config.example.php` to `config.php` and fill in real home.pl MySQL credentials (never commit `config.php` — it's already gitignored).
- No `.scaffold` siblings were created this run — nothing to reconcile.
- Address audit findings per your project's risk tolerance — PHP has no built-in audit tool; consider `local-php-security-checker` once dependencies (if any) are added.
