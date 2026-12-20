# Staging checklist (go/no-go before production)

Staging is a **second, separate install** of the app, with its own database, its own `APP_KEY` and synthetic data only, on
the same kind of host as production. Nothing here deploys to production: production waits for the owner's approval after
staging is verified.

Tick each box and write the date and your name next to anything you check on the real staging host.
Section 8 records what was rehearsed on a laptop (not the real host) and what is still open.

## 1. Before you start

- [ ] CI is green on the commit you will deploy, **including the Pest MySQL job**.
- [ ] A separate staging database and database user exist (never production's). `utf8mb4`.
- [ ] Staging URL is HTTPS and **not open to the public**: put HTTP basic auth or an IP allow-list in front (hPanel
      password-protect directory, or a `.htaccess` rule). Staging holds synthetic data, but its login page must not be a
      guessing target.
- [ ] The Hostinger checklist (`docs/HOSTINGER_CHECKLIST.md`) sections 1 to 4 are filled in for this account (PHP 8.3+,
      extensions, `mysqldump` works, document root is `public/`).
- [ ] You have the passphrase file for backups on the staging host (`~/.config/hms/backup-passphrase`, mode 600).

## 2. Build the release (on your computer or CI, never on the host)

```bash
git switch main && git pull
bash scripts/build-release.sh           # runs npm ci + npm run build, writes release/hms-<sha>.tar.gz
```

It refuses to build if tracked files have uncommitted changes, and the file contains no `.env`. Upload it to
`~/releases/` on the host (SFTP). Keep the **previous** release file there too: it is your rollback.

## 3. Environment settings (`.env` on the staging host)

Create it by hand on the host. Never commit it, never paste it into chat. Generate a **new** `APP_KEY`
(`php -r 'echo "base64:".base64_encode(random_bytes(32)),"\n";'`); staging must not share production's key.

| Setting | Staging value | Why |
|---|---|---|
| `APP_ENV` | `staging` | The deploy script checks it equals `DEPLOY_ENV`. Two-factor stays enforced (it is enforced everywhere except local/test). |
| `APP_DEBUG` | `false` | The script refuses `true`. |
| `APP_KEY` | new random key | Encrypts 2FA secrets and sessions. Back it up (`.env` is in `backup-files.sh`). |
| `APP_URL` | `https://<staging host>` | Used by the script's `/.env` exposure check and by links. |
| `DB_CONNECTION` `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | the staging database | Never production's. |
| `SESSION_DRIVER` `QUEUE_CONNECTION` `CACHE_STORE` | `database` | No Redis or daemons on shared hosting. |
| `SESSION_SECURE_COOKIE` | `true` | Cookies only over HTTPS. |
| `SESSION_ENCRYPT` | `true` | |
| `HOSPITAL_TIMEZONE` | `Asia/Kolkata` | Day boundaries for queue, tokens and reports. |
| `LOG_LEVEL` | `warning` | Logs must not hold patient data; keep them quiet. |
| `MAIL_MAILER` | `log` | The app sends no mail yet. |
| `HMS_ENFORCE_TWO_FACTOR` | **leave unset** | Setting it `false` turns 2FA off outside production. Never set it on staging. |
| `HMS_SMS_DRIVER` | `fake` | Patient portal sign-in codes are written to `storage/app/private/fake-sms/outbox.jsonl` on the host, never sent. The `/dev/sms` page does not exist on staging. Production refuses `fake`: it needs a DLT-registered provider (`docs/patient-portal.md`). |
| `HMS_PORTAL_HELP_PHONE` `HMS_PORTAL_HELP_HOURS` | the hospital's help desk | Shown to patients under "Need help?". |

Create the writable folders once: `storage/app/audit-exports`, `storage/framework/{cache/data,sessions,views}`,
`storage/logs`, `bootstrap/cache`.

## 4. Deploy

The deploy script is the **one already on the host**, so always take it from the release you are about to deploy:

```bash
cd "$HOME/hms-staging"
tar -xzf "$HOME/releases/hms-<sha>.tar.gz" -C . ./scripts            # refresh the scripts first
DEPLOY_ENV=staging APP_DIR="$HOME/hms-staging" MODE=artifact \
  ARTIFACT_PATH="$HOME/releases/hms-<sha>.tar.gz" bash scripts/deploy-hostinger.sh
```

The script, in order: checks `APP_ENV` and `APP_DEBUG`; maintenance mode on; unpacks the release (never touching `.env` or
`storage/`); checks the built frontend; `composer install --no-dev`; **`php artisan migrate --force`**; rebuilds config, route
and view caches; maintenance mode off; checks that `/.env` is not served. If it stops, the site stays in maintenance mode on
purpose; read the message.

- [ ] The script ended with "Deploy complete" and `GET /.env returned HTTP 404`.
- [ ] `php artisan migrate:status --pending` says no pending migrations.
- [ ] First install only: load synthetic data with `php artisan db:seed --force` and **write down the random passwords it
      prints once**. Do not set shared or easy passwords.
- [ ] `php artisan permissions:sync --check` reports no drift (run `permissions:sync` after any change to
      `config/permissions.php`).

## 5. Scheduled jobs (cron)

hPanel → Cron Jobs, or `crontab -e`. Use absolute paths.

| Purpose | Entry |
|---|---|
| Laravel scheduler, every minute | `* * * * * cd <APP_DIR> && php artisan schedule:run >> /dev/null 2>&1` |
| Nightly database backup | `15 2 * * * cd <APP_DIR> && DB_DATABASE=<db> BACKUP_PASSPHRASE_FILE=$HOME/.config/hms/backup-passphrase bash scripts/backup-db.sh >> $HOME/logs/hms-backup.log 2>&1` |
| Nightly files backup | `25 2 * * * cd <APP_DIR> && APP_DIR=<APP_DIR> BACKUP_PASSPHRASE_FILE=$HOME/.config/hms/backup-passphrase bash scripts/backup-files.sh >> $HOME/logs/hms-backup.log 2>&1` |

What the scheduler runs (`php artisan schedule:list`): `audit:verify` daily 01:30, `audit:export` daily 01:45 (writes
`storage/app/audit-exports/`, which `backup-files.sh` saves), `appointments:mark-no-shows` every 15 minutes.
There is no queue worker line: the app does not queue jobs or send mail today. Add one only if a feature starts to.

- [ ] `php artisan schedule:list` shows the three jobs.
- [ ] Run each by hand once: `php artisan audit:verify`, `php artisan audit:export <today UTC>`,
      `php artisan appointments:mark-no-shows` (each exits 0).
- [ ] The next morning: `storage/app/audit-exports/` has yesterday's file and the backup log shows both backups.

## 6. Verify on staging (use synthetic patients only)

Use a private window. Write the result next to each line.

**Login and two-factor**
1. [ ] Open the staging URL: you get the login page over HTTPS, and `/.env`, `/storage/logs/laravel.log` and `/vendor/` are not downloadable.
2. [ ] Log in as the **admin**. First time, you are sent to "Set up two-factor authentication": scan or type the key into an
       authenticator app, enter the 6-digit code, save the recovery codes.
3. [ ] Log out, log in again as the admin: after the password you are asked for a code and **cannot open any page until you
       enter it** (try `/reports` by typing it: you are sent back to the code page). A wrong code is refused.
4. [ ] Repeat the setup once for the doctor. Receptionist and nurse log in with the password only.

**One outpatient visit**
5. [ ] Reception: Walk-in check-in, pick a patient and a doctor, check in. A token (for example T-05) is issued.
6. [ ] Doctor (code at login): My queue, **Call in**, **Open**, fill chief complaint, notes, diagnosis, **Sign & complete**,
       confirm. The note shows "Signed".

**One inpatient admission through discharge**
7. [ ] Doctor or reception: Admit a patient into a free bed. The ward screen shows the bed as occupied.
8. [ ] Nurse: open the admission, move to another free bed with a reason. The old bed is free again.
9. [ ] Doctor: discharge with a note. The bed is free and the history lists admitted, moved and discharged.

**Reports and data**
10. [ ] Admin: Daily reports. Today's visits, admissions, bed moves and discharges include steps 5 to 9, and no patient name appears.
11. [ ] Try the filters: Yesterday, a branch, a future end date (refused with a message).
11a. [ ] Billing: log in as the billing user and open Daily reports. Only the Payments and refunds table shows (no visits, admissions or beds). As receptionist, doctor or nurse the sidebar has no Daily reports link and typing `/reports` shows 403.
**Patient portal (use a synthetic mobile number such as 90000 12345)**
11b. [ ] On a phone, open `/patient/sign-in`, enter the number and tap **Send code**. Read the code over SSH with `tail -1 storage/app/private/fake-sms/outbox.jsonl` (the number shows masked). Sign up with a synthetic name. The dashboard shows a UHID under My profile.
11c. [ ] Tap **Book an appointment**, pick a doctor and the first time, confirm. Reception's OPD desk (on the day) or Appointments list shows it with an **Online** tag; checking in issues a token that the patient's dashboard then shows.
11d. [ ] Sign up again with another number and the name and date of birth of an existing synthetic patient. The patient sees "We are confirming your details", and Reception's **Online sign-ups** lists it. Link it; the patient now sees that record.
11e. [ ] Sign out, then press Back: the sign-in page shows, not the previous pages. `/dev/sms` returns 404.
11f. [ ] Lab release: for a portal patient's test, the technician enters a result and a senior technician approves it. The patient's **Reports & prescriptions** still shows no report, and the report link opens "not found". The treating doctor opens **Lab results**, presses **Release to patient** and confirms; the patient now sees and opens the report. Another patient's account opening the same link gets "not found".
11g. [ ] Lab correction: the technician corrects that released result. The patient's **Reports & prescriptions** and the report link show the test as "Being updated. Your doctor will share the new result." with no value, and the report's Print button is off (printing shows only a notice). After a senior technician approves the correction, the same holds. After the treating doctor releases it, the report shows the new value as "Corrected result" with the earlier release time, and prints again. The other patient still gets "not found". On a phone, the report fits the screen with no sideways scrolling, each result shown as labelled lines.
11h. [ ] On a phone, open the patient's prescription, bill and receipt from **Reports & prescriptions** and **Bills & receipts**. Each fits the screen with no sideways scrolling and a full-size Print button; the prescription and bill show labelled lines (Dose, Frequency…; Qty, Unit price, Amount) and the bill's totals in two columns. From a staff computer, print the same prescription and bill: the printout is the usual table.
12. [ ] `php artisan restore:verify --expect-data` passes (records present and linked, audit chain intact).
13. [ ] `storage/logs/` has no new errors and no patient names.

## 7. Roll back

Decide which case applies before acting (full text: `docs/RUNBOOK.md` section 3).

**A. The release has no migrations** (check: the release notes, or `migrate:status --pending` is empty on the new code).
Redeploy the previous release file with the same command as section 4. The current script copies itself to a temporary
file first, so unpacking an older release over `scripts/` is safe. Then `php artisan up` if the script left maintenance
mode on, and re-run section 6, steps 1 and 5.

**B. The release has migrations.** Do not run `migrate:rollback` on live data. Take a backup first, then restore the
database **and** `.env` from the backup taken just before the deploy, redeploy the previous release, run
`php artisan restore:verify --expect-data`. Data entered since the backup is lost: record the time window.

**C. Unknown state after a failed deploy.** Leave maintenance mode on and investigate.

After any rollback note the cause, the window and whether data was lost.

## 8. Rehearsal record, and what is still open

**Rehearsed 2026-12-19 on a laptop** (not the Hostinger host): a separate install in its own folder served by PHP's built-in
server on `http://127.0.0.1:8651`, MySQL 8.4.13 in a container, `APP_ENV=staging`, `APP_DEBUG=false`, database
sessions/cache/queue, a new `APP_KEY`, synthetic data, no dev packages (`composer install --no-dev`).

| Step | Result |
|---|---|
| `build-release.sh` for the new release and for the previous `main` (the rollback target) | both built; neither contains `.env` |
| First install with the deploy script, `DEPLOY_ENV=staging` | passed: 15 migrations on MySQL, caches built (route cache works), `/.env` returned 404 |
| `db:seed --force` without dev packages | passed (seeders do not need Faker) |
| Upgrade deploy to the Phase 5 release | passed; "Nothing to migrate" (this release has no migrations) |
| Scheduler | `schedule:list` shows 3 jobs; `audit:verify`, `audit:export` and `appointments:mark-no-shows` run by hand, exit 0 |
| Admin 2FA setup, then login with code; code page cannot be skipped; doctor 2FA likewise | passed in a real browser |
| Outpatient: walk-in check-in (token T-05), call in, consultation, sign and complete | passed in a real browser |
| Inpatient: admit (doctor), move bed (nurse), discharge (doctor, after 2FA) | passed in a real browser; 3 history entries; bed freed |
| Reports as admin after the above | visits 10 to 11, admitted 4 to 5, 1 bed move, 1 discharge, occupancy back to 4 beds; no patient names |
| `restore:verify --expect-data` on staging | passed |
| MariaDB 10.11.20 (laptop, Docker): migrations, full test suite, backup, restore into a second MariaDB server | passed: 1277 tests, 0 failed; 48 tables / 872 rows restored; `restore:verify` output identical to the source, audit head hash identical |
| Rollback to the previous release (Case A), then roll forward | passed: the Phase 5 page returned 404 after rollback and 302 (login) after roll-forward; patients, visits and admissions unchanged |

Problems found and fixed during the rehearsal:
- The deploy script only accepted `APP_ENV=production`; it now takes `DEPLOY_ENV=staging|production` and they must match.
- The deploy script unpacks the release over `scripts/`, including itself. It now runs from a temporary copy, and section 4
  says to refresh the scripts from the new release first (a host running an older script rejects newer flags).
- Nothing built the release file the runbook refers to; `scripts/build-release.sh` now does.

**Still open: nothing here was done on the real Hostinger staging host.** The following need the account and cannot be
verified from a laptop:
- [ ] PHP version/extensions, limits, `mysqldump` and `openssl` available, and which engine the host runs (`docs/HOSTINGER_CHECKLIST.md`). Both engines are now tested on a laptop (below), so this is only a check of what the host has.
- [ ] HTTPS and the secure session cookie behind Hostinger's proxy (check the `Secure` flag on the session cookie and that
      `http://` redirects to `https://`).
- [ ] Cron on the host (every-minute scheduler allowed; the nightly backups run and the files appear).
- [ ] Disk quota against backup size; where the off-host copy goes and who holds the passphrase copy.
- [ ] Section 6 repeated end to end on the real staging URL.
- [ ] Production deployment: **not started**, waiting for the owner's approval after the items above.
