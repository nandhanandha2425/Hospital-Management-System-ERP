# Hostinger hosting checklist (Step 0)

Fill this in before the first deploy. Each value is a question to answer on the real host.
Do not guess. Record what the host reports, with the date.

> **Nothing about the hosting plan's actual limits has been verified yet.** The PHP
> version, extensions, memory and process limits, database engine, data-centre location
> and cron behaviour below are all assumptions until someone checks them on the account
> in question. Hostinger plans change. Re-check before every go-live.

## 0. Account and plan

| Item | Value (fill in) | Verified by / date |
|---|---|---|
| Hostinger plan name | | |
| Plan limits page reviewed (CPU, RAM, processes, inodes, bandwidth) | | |
| Data-centre location (India option available? chosen?) | | |
| Backups included by Hostinger? Retention? (not a substitute for our own backups) | | |
| Who holds the account login, and is 2FA enabled on it? | | |

## 1. PHP

Run over SSH: `php -v`, `php -m`, and `php -i | grep -E 'memory_limit|max_execution_time|upload_max_filesize|post_max_size|max_input_vars'`

| Check | Required | Actual | OK? |
|---|---|---|---|
| PHP version | 8.3 or later (composer platform is pinned to 8.3.0) | | |
| Extension: `pdo_mysql` | yes | | |
| Extension: `mbstring` | yes | | |
| Extension: `openssl` | yes (backups) | | |
| Extension: `ctype`, `json`, `tokenizer`, `xml`, `dom`, `fileinfo`, `bcmath`, `intl` | yes | | |
| Extension: `zip` | recommended | | |
| Extension: `gd` or `imagick` | only if image uploads are added | | |
| Extension: `redis`, `pcntl`, `swoole` | **not needed** (no Redis, no daemons) | | |
| `memory_limit` | at least 256M for composer and migrations; record the real value | | |
| `max_execution_time` | record; `migrate` may need more on a slow host | | |
| `max_input_vars` | record; large permission and form payloads need headroom | | |
| `post_max_size` / `upload_max_filesize` | record; set the upload ceiling in the app to match | | |
| Max processes (PHP-FPM / entry processes) | record the account limit | | |
| `php` on the CLI is the same version as the web PHP | yes | | |

Set the PHP version in hPanel and confirm it with `php -v` over SSH. Web and CLI can differ.

## 2. Database

Run `SELECT VERSION();` in phpMyAdmin or via `mysql` over SSH.

| Check | Value (fill in) |
|---|---|
| Engine and version (MySQL 8.x or MariaDB 10.x/11.x?) | |
| Database name and user created in hPanel | |
| Remote access needed? (no: the app connects from localhost) | |
| `DB_HOST` | |
| Character set / collation (utf8mb4 required) | |
| Can the user run `CREATE DATABASE` for the restore test? (it needs a scratch DB) | |
| Can the user run `mysqldump --single-transaction` without the PROCESS privilege? (run `backup-db.sh` once) | |

Migrations must stay portable between MySQL 8 and MariaDB (see `docs/DECISIONS.md`).
MariaDB 10.11 was tested on a laptop (full suite, backup and restore, see `docs/STAGING_CHECKLIST.md`); if the host runs a different MariaDB version, repeat the migrations there once before go-live.

## 3. SSH and Git

| Check | Value (fill in) |
|---|---|
| SSH access enabled in hPanel; user and port | |
| SSH key added (no password logins for deploys) | |
| `git --version` on the host | |
| Repository access: deploy key (read-only) added to the Git host | |
| `git fetch` works from the host | |
| `composer --version` on the host, or `composer.phar` in `$HOME` | |
| `node` on the host? (not needed: frontend is built in CI, never on the host) | |

## 4. Document root and file layout

The web server must serve only `public/`. The rest of the app stays outside the web root.

| Check | Required | Verified |
|---|---|---|
| Hostinger document root points at `.../hms/public` (not the app root, not `public_html` holding the app) | yes | |
| App code lives outside `public_html` (for example `~/hms`) | yes | |
| `.env` is NOT reachable: `curl -I https://<domain>/.env` returns 403 or 404, never 200 | yes | |
| `storage/` and `bootstrap/cache/` are writable by PHP, and not web-served | yes | |
| `public/storage` symlink created (`php artisan storage:link`) | yes | |
| Directory listing is off (no `Options +Indexes`) | yes | |

## 5. Cron

Add these in hPanel → Cron Jobs (or `crontab -e` over SSH). Replace `<APP_DIR>` with the
absolute path of the app root.

| Purpose | Entry | Verified |
|---|---|---|
| Laravel scheduler (every minute) | `* * * * * cd <APP_DIR> && php artisan schedule:run >> /dev/null 2>&1` | |
| Nightly encrypted DB backup | `15 2 * * * cd <APP_DIR> && DB_DATABASE=<db> BACKUP_PASSPHRASE_FILE=$HOME/.config/hms/backup-passphrase bash scripts/backup-db.sh >> $HOME/logs/hms-backup.log 2>&1` | |
| Nightly encrypted files backup (`.env` with APP_KEY, `storage/app`) | `25 2 * * * cd <APP_DIR> && APP_DIR=<APP_DIR> BACKUP_PASSPHRASE_FILE=$HOME/.config/hms/backup-passphrase bash scripts/backup-files.sh >> $HOME/logs/hms-backup.log 2>&1` | |

**Queue worker.** The database queue is drained by the scheduler, not by a daemon. Once the
scheduler is set up, add this to the scheduled tasks in `routes/console.php` (an app change,
not made by the CI/deploy work):

```php
Schedule::command('queue:work --stop-when-empty --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(2);
```

`--stop-when-empty` makes the worker exit as soon as the queue is empty, and `--max-time`
keeps it below the one-minute cron interval. The `withoutOverlapping` lock stops two workers
running at once.

Hostinger may not allow sub-minute cron, so queued work runs at most once a minute. Keep
anything time-critical out of the queue, or accept the delay.

## 6. Backups

| Item | Value (fill in) |
|---|---|
| Backup directory (`BACKUP_DIR`) outside the web root | |
| Passphrase file path, permissions `600`, not in git | |
| Second copy of the passphrase in a password manager (owner named) | |
| Off-host copy: where, how, who can access it | |
| Retention (`BACKUP_KEEP`) | |
| First successful `backup-db.sh` run (date) | |
| First successful `restore-db-test.sh` run (date) | |
| `php artisan restore:verify --database=<scratch> --expect-data` passed on that restore (date) | |
| First successful `backup-files.sh` and `restore-files-test.sh` run (date) | |

A backup that has not been restored is not a backup. Run `restore-db-test.sh` before go-live
and at least monthly afterwards.

## 7. HTTPS

| Check | Verified |
|---|---|
| SSL certificate issued and auto-renewing in hPanel | |
| `APP_URL` in `.env` starts with `https://` | |
| HTTP redirects to HTTPS (for example via a `.htaccess` rule in `public/`, added by the team) | |
| `SESSION_SECURE_COOKIE=true` in `.env` | |
| HSTS considered once HTTPS is stable | |

## 8. PHP limits and app settings

| Item | Value (fill in) |
|---|---|
| `APP_ENV=production`, `APP_DEBUG=false` in the host's `.env` | |
| `APP_KEY` generated on the host, never copied from a dev machine | |
| `LOG_LEVEL` (warning or higher) | |
| Log files outside the web root and rotated (check disk use) | |
| Disk quota vs. backup size (measure after the first backup) | |
| Patient portal: `HMS_SMS_DRIVER` is `disabled` until a DLT-registered SMS provider is connected (`docs/patient-portal.md`); `HMS_PORTAL_HELP_PHONE` is the real help desk number | |
| Outbound HTTPS from PHP to the SMS provider's API is allowed (needed once a provider is connected) | |

## 9. Go / no-go

Every row must be "Go" before patient-facing use. A "No-go" blocks go-live.

| Gate | Status (Go / No-go) | Evidence (link or note) |
|---|---|---|
| PHP version and extensions confirmed on the host | | |
| Database engine confirmed (`SELECT VERSION();`) | | |
| Document root serves only `public/`; `/.env` is not reachable | | |
| HTTPS enforced; certificate renews automatically | | |
| Deploy dry run with `scripts/deploy-hostinger.sh` completed | | |
| Rollback exercised once (see `docs/RUNBOOK.md`) | | |
| Scheduler cron running (`schedule:run` log shows activity) | | |
| Queue worker running via the scheduler | | |
| Encrypted backup written and restored successfully into scratch DB | | |
| Passphrase stored in a second safe place; owner named | | |
| Data is synthetic only. No real patient data on this host before the legal and data-protection review is signed off | | |
| Admin accounts created and 2FA enabled for doctors, billing and admins | | |
| Limits verified on the actual plan (section 0 and section 1) | | |

Sign-off: name, role, date.
