# Operations runbook

Covers deploy, rollback, backup and restore testing, and incident basics for the Hospital
ERP on Hostinger shared hosting. Read `docs/HOSTINGER_CHECKLIST.md` first. Nothing here
has been rehearsed on the production host yet. Mark each procedure as "exercised" with a
date when it has been run for real.

**Golden rules**

1. Never paste patient data into a ticket, chat, commit, log or PR. That includes names,
   mobile numbers, UHIDs, clinical notes, and request bodies. Refer to record IDs only,
   and only when the ID is needed.
2. Never commit `.env`, passphrases, dumps or `.my.cnf`. The CI secrets scan blocks some of
   this, but it is a tripwire, not a guarantee.
3. The live database is changed only by migrations run through the deploy script, or by
   a named person in a recorded change.

---

## 1. Roles and who to tell

| Role | Responsibility | Contact (fill in) |
|---|---|---|
| Deploy owner | Runs deploys and rollbacks | |
| Hospital ERP admin | Accounts, branch setup, user lockouts | |
| Clinical lead | Decides when clinical workflows must stop | |
| Data protection officer / privacy contact | Any suspected data exposure | |
| Hosting account owner | Hostinger login, plan, DNS, SSL | |

If a patient-data exposure is suspected, tell the data protection contact **first**, before
any other investigation, and do not forward the affected data.

---

## 2. Deploy

Pre-conditions: CI is green on `main`, the Pest MySQL job included, and the release file
(`hms-<sha>.tar.gz`, built with `bash scripts/build-release.sh`, containing `public/build/`) is
available on the host. The deploy script is the one already on the host: unpack the new release's
`./scripts` first (`tar -xzf <release> -C "$HOME/hms" ./scripts`). Staging uses the same script with
`DEPLOY_ENV=staging`; see `docs/STAGING_CHECKLIST.md`, which must be complete before production.

1. Take a backup first (section 4). Confirm the file appeared.
2. Announce the window to the clinical lead (the site will show maintenance mode).
3. Over SSH:
   ```bash
   cd "$HOME/hms"
   APP_DIR="$HOME/hms" MODE=artifact \
   ARTIFACT_PATH="$HOME/releases/hms-<sha>.tar.gz" \
     bash scripts/deploy-hostinger.sh
   ```
   Or, if the host pulls code from Git, `MODE=git GIT_REF=<tag>`. In git mode the built
   frontend must already be present on the host, because `public/build` is not in git.
4. Read the output. The script refuses to run unless `.env` says `APP_ENV=production` and
   `APP_DEBUG=false`. It ends with a check that `/.env` is not served. Anything other than
   HTTP 200 passes.
5. Smoke test in a browser: log in as a test admin, open the dashboard, check one list page.
   Check `storage/logs/` for new errors.
6. Record the deploy: date, commit SHA, who ran it, and the outcome.

If the script fails, the site stays in maintenance mode, which is intentional. Read the
error, then either fix and re-run the script, or go to section 3.

---

## 3. Rollback

Rollback depends on what changed. Decide which case applies before acting.

**Case A: code only, no migrations in the release.**

1. `php artisan down --retry=60`
2. Redeploy the previous artifact with the same script (`ARTIFACT_PATH` of the previous
   release). The script is idempotent and runs `migrate --force`, which is a no-op.
3. `php artisan up`, then smoke test.

**Case B: the release included migrations.**

Migrations are not automatically reversible in production. Do not run `migrate:rollback`
on live data without the deploy owner and the hospital ERP admin agreeing.

1. `php artisan down`
2. Restore the database from the backup taken just before the deploy (section 4.3 style,
   but into the live database). Only with explicit approval from the deploy owner. Data
   entered since the backup will be lost, so record the time window and tell the clinical
   lead.
3. Redeploy the previous artifact.
4. `php artisan up`, then smoke test.

**Case C: "php artisan up" after a failed deploy with unknown state.** Do not bring the site
up. Investigate first.

After any rollback, record the cause, the time window affected, and whether any data was
lost or re-entered.

---

## 4. Backup and restore test

The full picture (what is saved, the `.env`/APP_KEY rule, the record-and-link check
`php artisan restore:verify`, and the rehearsal results) is in `docs/backup-and-restore.md`.

### 4.1 Take a backup

```bash
cd "$HOME/hms"
DB_DATABASE=hms BACKUP_DIR="$HOME/backups/hms" \
BACKUP_PASSPHRASE_FILE="$HOME/.config/hms/backup-passphrase" \
MYSQL_DEFAULTS_FILE="$HOME/.my.cnf" \
  bash scripts/backup-db.sh
```

Credentials come from `~/.my.cnf` (or `MYSQL_DEFAULTS_FILE`), not from the command line.
The file is `$BACKUP_DIR/hms-<UTC timestamp>.sql.gz.enc`. It is gzip-compressed, then
AES-256-CBC encrypted with PBKDF2. The script keeps the newest `BACKUP_KEEP` files
(default 14).

Also save `.env` and `storage/app` (it holds the APP_KEY that decrypts staff two-factor secrets):
`APP_DIR="$HOME/hms" BACKUP_PASSPHRASE_FILE=... bash scripts/backup-files.sh`.

Schedule both with cron (see the checklist, section 5).

### 4.2 Verify a backup by restoring it into a scratch database

```bash
DB_DATABASE=hms BACKUP_DIR="$HOME/backups/hms" \
BACKUP_PASSPHRASE_FILE="$HOME/.config/hms/backup-passphrase" \
MYSQL_DEFAULTS_FILE="$HOME/.my.cnf" \
  bash scripts/restore-db-test.sh
```

It restores the newest backup into `hms_restore_test` (or `RESTORE_DB`), prints table names
and row counts, then drops the scratch database. Set `KEEP_SCRATCH=1` only when someone needs
to inspect it, and drop it afterwards. The scratch database holds real data if the source
does, so treat it with the same care.

Then check the restored copy has patient, visit, admission and billing records, linked:
`php artisan restore:verify --database=hms_restore_test --expect-data` (use `KEEP_SCRATCH=1` for the restore,
then drop the scratch database). Compare the table counts with the expected ones from the live database. Do not paste the
counts into a ticket without checking they are not identifying (they normally are not).

Schedule: before go-live, then at least monthly. Record each result.

### 4.3 Restore for real (disaster recovery)

Same steps as 4.2, but load into the live database name, only after the deploy owner and
hospital ERP admin agree. Put the site in maintenance mode first. Losing data since the
backup must be accepted in writing.

### 4.4 Passphrase

- The passphrase file lives at `~/.config/hms/backup-passphrase` with mode `600`.
- A second copy is held in the password manager by a named person.
- Without the passphrase, the backups are useless. Test that the second copy works, during the
  monthly restore test.
- Rotating the passphrase: keep the old passphrase until all backups encrypted with it have
  aged out or been re-encrypted.

---

## 5. Incident basics

### 5.1 Severity

| Level | Example | First action |
|---|---|---|
| SEV1 | Patient data exposed, data loss, site down during OPD hours | Tell the DPO and clinical lead now. Maintenance mode if needed. |
| SEV2 | A feature broken for many users (for example billing or lab results) | Tell the deploy owner and ERP admin within 1 hour. Consider rollback. |
| SEV3 | Single-user or cosmetic issue | Log a ticket with record IDs only. |

### 5.2 First steps for any incident

1. Note the time and what was observed. Do not start changing things before writing this down.
2. Check `storage/logs/laravel.log` for new errors. **Read it, then share only the
   exception class, the file and line, and the record ID.** Logs must not contain patient
   names, mobile numbers, clinical text or request bodies (`docs/DECISIONS.md`). If a log line
   does contain them, treat it as a SEV1 privacy incident.
3. Check disk space and the backup timestamp.
4. If the cause is a bad deploy, follow section 3.

### 5.3 Suspected data exposure

1. Do not delete evidence. Do not reply to the reporter with details.
2. Tell the data protection contact immediately.
3. Rotate the affected secrets (`APP_KEY` only with a plan, since it encrypts data; database
   passwords; mail credentials).
4. Write a short timeline. Keep it in a restricted place, not in a public ticket.

### 5.4 What not to paste into tickets, chats or PRs

- Patient names, dates of birth, UHIDs, mobile numbers, addresses, Aadhaar numbers, ABHA
  IDs, insurance IDs.
- Clinical notes, lab values, prescriptions, diagnoses, vitals.
- Full request or response bodies, session cookies, tokens, `.env` contents, database dumps.
- Screenshots that show any of the above.

Use record IDs (for example the internal patient record number) only where needed, and
describe the problem in words. If someone has already pasted this data, do not copy it
elsewhere. Tell the data protection contact.

---

## 6. Post-incident

Within 5 working days, write a short review: timeline, cause, impact (counts only), what
changed, and what would have caught it sooner. Keep patient data out of the review.
