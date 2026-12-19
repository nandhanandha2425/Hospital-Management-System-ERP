# Backup and restore

What is backed up, how, how to prove it restores, and what has and has not been verified. Synthetic data only in the tests
described here. The step-by-step procedure for a real incident is in `docs/RUNBOOK.md` section 4.

## What must be saved

| What | Where it lives | How | Script |
|---|---|---|---|
| All patient, visit, admission, lab, pharmacy, billing and audit records | MySQL database | encrypted `mysqldump` | `scripts/backup-db.sh` |
| `.env` (settings, secrets and **APP_KEY**) | app root | encrypted copy | `scripts/backup-files.sh` |
| `storage/app`: daily audit exports (`audit-YYYY-MM-DD.jsonl.gz`) and any files the app stores | `storage/app/` | encrypted `tar` | `scripts/backup-files.sh` |

**Uploaded files.** The app has no patient or document upload today (nothing writes to a disk other than the audit export).
`backup-files.sh` already includes all of `storage/app`, so if uploads are added later they are covered without changes.
Do not store uploads under `public/`.

**APP_KEY is part of the data.** Staff two-factor secrets are encrypted in the database with APP_KEY. A restore with a
different key leaves every doctor, billing and admin account unable to pass the second step, and they would all need their
two-factor reset by an admin. Back up `.env` with the database, and restore both together. `restore-files-test.sh` checks the key is in the backup
and, with `LIVE_APP_DIR`, that it equals the live key (compared by hash, never printed).

Not backed up because the deploy rebuilds it: `vendor/`, `public/build/`, caches, sessions, logs.

## Take the backups

Both scripts use the same passphrase file (mode 600, outside the web root, a second copy in a password manager) and keep the
newest `BACKUP_KEEP` (14) files. Output files are readable only by the owner.

```bash
cd "$HOME/hms"
export BACKUP_DIR="$HOME/backups/hms" BACKUP_PASSPHRASE_FILE="$HOME/.config/hms/backup-passphrase"
DB_DATABASE=hms MYSQL_DEFAULTS_FILE="$HOME/.my.cnf" bash scripts/backup-db.sh      # hms-<UTC time>.sql.gz.enc
APP_DIR="$HOME/hms"                                    bash scripts/backup-files.sh # files-<UTC time>.tar.gz.enc
```

Schedule both nightly (cron lines in `docs/HOSTINGER_CHECKLIST.md` section 5). Copy the newest files **off the host** (another
account, or storage the hospital controls). A backup that sits only beside the database does not survive losing the account.

## Prove a backup restores (do this before go-live and monthly)

1. **Restore into a separate test environment**, never the live database. Best: a different MySQL server or account. On shared
   hosting, a scratch database in the same account (the script creates and drops it):

   ```bash
   DB_DATABASE=hms RESTORE_DB=hms_restore_test KEEP_SCRATCH=1 bash scripts/restore-db-test.sh
   ```

   It decrypts and loads the newest backup (streamed, no plaintext file) and prints table row counts only.
2. **Check records are present and linked**, against the restored copy:

   ```bash
   php artisan restore:verify --database=hms_restore_test --expect-data
   ```

   Read-only. It prints counts and checks, never patient data. It fails if patients, visits, admissions, invoices or
   payments are missing, or if any of these links is broken: visit to patient, admission to patient, admission history,
   each admitted patient holds exactly one bed, each occupied bed holds an admitted patient, invoice to patient (and to the
   visit's own patient), invoice lines, payment to invoice, refund to a payment of the same invoice, branch agreement. It also
   re-walks the audit hash chain.
3. **Compare with the live database**: run `php artisan restore:verify --expect-data` on the live database (it is read-only)
   and compare the two outputs. Only the database name line should differ, and the audit head hash should match.
4. **Drop the scratch database** (`DROP DATABASE hms_restore_test`). It holds real patient data if the source does.
5. **Files**: `LIVE_APP_DIR="$HOME/hms" bash scripts/restore-files-test.sh` unpacks the newest file backup into a temporary
   directory, checks `.env` and APP_KEY and lists the audit export file names, then deletes the directory.
6. Record the date and result in `docs/HOSTINGER_CHECKLIST.md` section 6.

## Real restore (disaster)

Follow `docs/RUNBOOK.md` section 4.3: maintenance mode, restore the database **and** `.env` from the same time, redeploy the
matching release, run `php artisan restore:verify --expect-data`, then `php artisan up`. Data entered after the backup is lost:
tell the clinical lead the time window.

## Verification record

Rehearsed on 2026-12-19, on a laptop, with **synthetic data only**. This is not the Hostinger host (see
`docs/STAGING_CHECKLIST.md` for what remains).

| Step | Result |
|---|---|
| Source: MySQL 8.4.13, database seeded with synthetic Phase 1 to 4 data (60 patients, 10 visits, 4 admissions, 6 invoices, 5 payments, 2 refunds, 16 beds, 4 audit rows) | `restore:verify --expect-data` passed |
| `backup-db.sh` against the source (`mysqldump --single-transaction`, gzip, AES-256 with PBKDF2) | 28 KB encrypted file, header "salted" OpenSSL data, written only once complete |
| `restore-db-test.sh` into a **second, separate MySQL 8.4.13 server** (different port), scratch database kept | 48 tables, 869 rows restored |
| `restore:verify --expect-data` against the restored database | passed; every count and link line identical to the source; **audit head hash identical** (`495fb384...672a`) |
| Same steps on **MariaDB 10.11.20** (two separate servers): migrate, seed, `backup-db.sh`, `restore-db-test.sh`, `restore:verify --expect-data` | passed: 48 tables, 872 rows; every line identical to the source; audit head hash identical (`8f6c4c74...c23e`). The same `mysqldump`/`mysql` commands work, no script change needed |
| `backup-files.sh` then `restore-files-test.sh` with `LIVE_APP_DIR` | `.env` and APP_KEY present and equal to live; `storage/app` restored with the audit export file; temporary directory removed |
| Damage detection (automated tests): wrong parent, admitted patient without a bed, edited audit row, empty database | each one fails the check (`tests/Feature/Ops/RestoreVerifyTest.php`) |

Findings fixed while doing this: the restore script's row-count loop could be cut short if the mysql client read the loop's
input (fixed: `</dev/null`); there was no script to build the release file or to save `.env` and `storage/app` (added).

Not verified: a backup/restore on the real Hostinger account (mysqldump privileges, disk quota, cron, off-host copy).
`docs/HOSTINGER_CHECKLIST.md` section 2 and 6 list what to confirm there.
