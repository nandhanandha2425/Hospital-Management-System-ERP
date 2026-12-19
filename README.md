<img src="assets/icon.svg" width="64" height="64" alt="">

# Hospital Management System ERP

Created in [T3 Code](https://t3.codes).

> **SYNTHETIC DATA ONLY.** This repository, its seeders, fixtures, tests and sample
> data must contain only invented data. Never commit, paste, log or load real patient
> data here. Real patient data is not permitted on development machines, CI, or the
> pre-go-live host. See [`docs/DECISIONS.md`](docs/DECISIONS.md).

## Purpose

An ERP for a single Indian hospital (50 to 100 beds at first, with every domain table
carrying `branch_id` for future multi-branch use). Modules cover outpatient care
(appointments, walk-ins, tokens, encounters), patient registration with duplicate
detection, clinical notes, lab, pharmacy, billing and an audit trail. Permissions are
enforced on the server, not only in the UI.

Out of scope for now: ABHA/ABDM, GST, PM-JAY/TPA, SMS/WhatsApp, radiology.

## Stack

- Laravel 12 on PHP 8.3 (composer platform pinned to 8.3.0)
- Inertia.js with Vue 3, TypeScript and Tailwind CSS (Vite for the build)
- MySQL 8 for development and production (MariaDB may be used on Hostinger, so migrations
  must be portable)
- Database-backed queue, cache and session. No Redis, no daemons, no Reverb.
- Pest for tests, Pint for PHP formatting, ESLint and Prettier for frontend
- Target hosting: Hostinger shared hosting, deployed over SSH with cron for the scheduler

## Quick start

Requirements: PHP 8.3+ with the usual Laravel extensions, Composer, Node 22, Docker.

```bash
docker compose up -d mysql          # wait until the mysql service reports healthy
cp .env.example .env
composer install
npm ci
php artisan key:generate
php artisan migrate
npm run dev                         # Vite dev server; in another terminal: php artisan serve
```

The local `.env.example` points at the compose database (`hms`, user `hms`). The
credentials in `docker-compose.yml` and `.env.example` are for local development only.

### Try it with synthetic demo data

```bash
php artisan db:seed                 # 60 demo patients, visits, admissions, invoices; prints one password per demo user, once
php artisan serve                   # with `npm run dev` running, or after `npm run build`
```

Log in at the printed address with `reception@example.test`, `doctor@example.test`, `nurse@example.test`,
`billing@example.test` or `admin@example.test` and the password the seeder printed. The passwords are random on every
seed run; run `php artisan db:seed --class=DemoUsersSeeder` to get fresh ones.

The doctor, billing and admin roles must set up two-factor login (an authenticator app) on first use. For a quick local
look only, set `HMS_ENFORCE_TWO_FACTOR=false` in `.env`. Never turn it off on staging or production.

## Tests

```bash
./vendor/bin/pest                   # default: in-memory SQLite (phpunit.xml)
```

Run the same suite on MySQL. Use a separate database so `RefreshDatabase` never touches
`hms`:

```bash
docker compose exec mysql mysql -uroot -proot_local_only -e "CREATE DATABASE IF NOT EXISTS hms_test"
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=hms_test \
DB_USERNAME=root DB_PASSWORD=root_local_only ./vendor/bin/pest
```

Environment variables set on the command line override the `<env>` values in
`phpunit.xml`, because those values do not use `force="true"`. CI does the same thing in
its MySQL job (`.github/workflows/tests.yml`).

Lint and format checks (CI runs these too, read-only):

```bash
./vendor/bin/pint --test
npx eslint .
npm run format:check
```

Build the frontend with `npm run build`. The production frontend is built in CI and
uploaded with the release, not built on the host.

## CI

| Workflow | What it checks |
|---|---|
| `.github/workflows/tests.yml` | Pest on SQLite, Pest on MySQL 8, `composer audit` (blocking), `npm audit` (warning only) |
| `.github/workflows/lint.yml` | Pint `--test`, ESLint, Prettier check |
| `.github/workflows/secrets-and-phi-check.yml` | Tripwire for Aadhaar-shaped numbers, committed `.env` files and SQL dumps |

## Deployment and operations

- [`docs/HOSTINGER_CHECKLIST.md`](docs/HOSTINGER_CHECKLIST.md): Step 0 checklist for the
  hosting account. Nothing about the plan's limits has been verified yet.
- [`docs/RUNBOOK.md`](docs/RUNBOOK.md): deploy, rollback, encrypted backup and restore
  test, incident basics.
- [`docs/STAGING_CHECKLIST.md`](docs/STAGING_CHECKLIST.md): step-by-step staging go/no-go
  (environment, migrations, cron, verification, rollback). Do this before production.
- [`docs/backup-and-restore.md`](docs/backup-and-restore.md): what is backed up, how to prove it
  restores, and the verification record.
- [`docs/reports.md`](docs/reports.md): the daily reports (OPD, admissions, occupancy, payments).
- `scripts/build-release.sh`: builds the release file (code plus built frontend).
- `scripts/deploy-hostinger.sh`: idempotent deploy over SSH. Refuses to run unless `APP_ENV`
  equals `DEPLOY_ENV` (`production` by default, or `staging`) and `APP_DEBUG=false`.
- `scripts/backup-db.sh` and `scripts/restore-db-test.sh`: encrypted database backup and a
  restore test into a scratch database. `scripts/backup-files.sh` and
  `scripts/restore-files-test.sh`: the same for `.env` and `storage/app`.
- `php artisan restore:verify`: read-only check that a restored database has patient, visit,
  admission and billing records, linked.

## Documentation

- [`docs/DECISIONS.md`](docs/DECISIONS.md): locked product, data and architecture decisions.
  Read it before changing anything.
- [`docs/HOSTINGER_CHECKLIST.md`](docs/HOSTINGER_CHECKLIST.md)
- [`docs/RUNBOOK.md`](docs/RUNBOOK.md)
