---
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
---

## Why this stack

The brief was explicit, not a soft preference: PHP 8 REST JSON endpoints with raw PDO prepared statements and native PHP sessions, a vanilla HTML5/CSS3/ES6-JS frontend using fetch() with no frameworks or build tools, MySQL 8.0 (utf8mb4) on home.pl shared hosting. The registry's vetted default for a PHP web app is Laravel, but Laravel's Eloquent ORM, Blade templates, and framework sessions would directly contradict the stated requirement, so this is recorded as an off-registry pick rather than steering toward the vetted card. Backend stays fully dependency-free — no Composer — matching "zero frameworks or build tools" literally. Authentication is in scope (admin-created accounts, salted password hashes, native `$_SESSION`-based login) and is covered by PHP's built-in `password_hash`/`password_verify` and session functions, no framework module needed. This stack fails two of the four agent-friendly gates (no enforced conventions without a framework; JS side is untyped) — a known, deliberately accepted trade-off, not an oversight; compensating conventions belong in this project's CLAUDE.md/AGENTS.md. Deployment is home.pl shared hosting via FTP/cPanel upload; CI runs on GitHub Actions with auto-deploy on merge to main.
