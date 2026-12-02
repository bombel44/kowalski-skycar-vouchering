# 10xDevs Project - Kowalski Skycar Vouchering

A web app for a single car service workshop to track employee working hours
and calculate payroll. Admins manage employees and hourly rates and review
everyone's hours/earnings; employees clock in/out and see only their own
daily/weekly/monthly hours and earnings.

Stack: plain PHP 8 (PDO, prepared statements, native `$_SESSION`), vanilla
HTML5/CSS3/ES6 JS (`fetch()`, no build step), MySQL 8.0 (`utf8mb4`). No
Composer, no framework, no npm. See `context/foundation/tech-stack.md` for
the rationale and `context/foundation/prd.md` for functional requirements.

## Requirements

- PHP 8.0+ with the `pdo_mysql` extension
- MySQL 8.0 (or compatible) reachable from your machine
- No Composer, no npm — nothing else to install

## Setup

1. Create a database and run the migrations in order:

   ```bash
   mysql -h <host> -P <port> -u <user> -p <database> < migrations/0001_create_users.sql
   mysql -h <host> -P <port> -u <user> -p <database> < migrations/0002_create_employee_rates.sql
   mysql -h <host> -P <port> -u <user> -p <database> < migrations/0004_create_work_sessions.sql
   ```

2. Seed the first admin account (there is no sign-up UI, so this is the only
   way to create the initial admin):

   ```bash
   php -r "echo password_hash('your-chosen-password', PASSWORD_DEFAULT) . PHP_EOL;"
   cp migrations/0003_seed_admin.sql.example migrations/0003_seed_admin.sql
   # paste the generated hash into migrations/0003_seed_admin.sql, then:
   mysql -h <host> -P <port> -u <user> -p <database> < migrations/0003_seed_admin.sql
   ```

   `migrations/0003_seed_admin.sql` is gitignored — the real hash must never
   be committed. Delete the local file after seeding if you like.

3. Copy the config template and fill in your real DB credentials:

   ```bash
   cp config.example.php config.php
   ```

   `config.php` is gitignored and must never be committed.

## Running locally

From the repo root, serve `public/` with PHP's built-in server:

```bash
php -S localhost:8000 -t public
```

Open `http://localhost:8000` and log in with the admin account you seeded.

## Running tests

```bash
php tests/run.php
```

This runs the full integration suite (`tests/Integration/`) against the
database configured in `config.php`, each test isolated via a transaction
rollback (see `context/foundation/test-plan.md` for the testing strategy and
risk map). It should exit 0 and report all cases passing.

## Deploying to home.pl

Hosting is home.pl shared hosting (cPanel), deployed via GitHub Actions on
merge to `main`:

1. In cPanel, create the MySQL database and user, and run the migrations
   from `migrations/` against it (same order as in Setup above) via
   phpMyAdmin or a remote `mysql` client pointed at `mysql8:3380`.
2. On the host, create `config.php` from `config.example.php` with the
   production DB credentials (host `mysql8`, port `3380`). Never commit this
   file.
3. Point the domain/subdomain's document root at `public/`. Note the repo
   root (not just `public/`) must be uploaded, since `public/api/*.php`
   requires files from `src/` via relative paths — only the document root
   changes, not what gets deployed.
4. In the GitHub repo settings, add these secrets (Settings → Secrets and
   variables → Actions), matching your home.pl FTP account:
   - `FTP_SERVER`
   - `FTP_USERNAME`
   - `FTP_PASSWORD`
   - `FTP_SERVER_DIR` — the remote path to deploy into (e.g. the domain's
     `public_html`-equivalent root), optional if the FTP account's home
     directory is already the right place
5. Push to `main` — `.github/workflows/deploy.yml` lints every `.php` file,
   then mirrors the repo over FTP via `SamKirkland/FTP-Deploy-Action`,
   excluding dev-only paths (`context/`, `tests/`, `.claude/`, `.github/`,
   docs, etc.) and both config files. It never deletes files on the host
   that aren't in the upload (`dangerous-clean-slate: false`), so
   `config.php` from step 2 survives every deploy.
