# Locked decisions (shared brief for everyone working on this repo)

- Product: Hospital Management System ERP for an Indian hospital. Single branch (50-100 beds) first, but every domain table carries `branch_id`.
- Stack: Laravel 12, PHP 8.3-compatible (composer platform pinned to 8.3.0), Inertia + Vue 3 + TypeScript + Tailwind, Pest tests, Pint formatting.
- Database: MySQL 8 target (Hostinger may run MariaDB: write portable migrations; no JSON-specific features; generated columns only where both support them). Tests run on in-memory SQLite by default, so do not rely on engine-specific SQL without a guard. CI also runs the suite on MySQL.
- Hosting: Hostinger shared hosting. No Redis, no daemons, no Reverb. Queue/cache/session use the database driver; the scheduler runs by cron every minute. Frontend is built in CI/locally, never on the host.
- Data: synthetic data ONLY. Never commit or log real patient data. The seeder must refuse to run when APP_ENV=production.
- Logs: never log patient names, mobile numbers, clinical text or request bodies. Reference record IDs only.
- Roles (7 groups): receptionist, doctor, nurse, lab_technician, pharmacist, billing, admin. Sub-roles are permissions (for example `lab.results.approve`, super admin). Roles add up when a user holds several.
- Permissions are enforced on the server (Laravel Policies/Gates). Hiding UI is cosmetic. Permission names are `module.action` strings defined once in `config/permissions.php`.
- Branch scope: users belong to one or more branches; queries are limited to them.
- Accounts: admin-created only (no self-registration). Deactivate, never delete. Doctors, billing and admins get 2FA.
- Lab: `lab.results.enter` and `lab.results.approve` are separate; the server rejects approval by the user who entered the result.
- Refunds: the requester can never approve their own refund.
- Audit: append-only, hash-chained `audit_logs` (user, branch, action, entity, entity_id, reason, ip, time). Chart opens, creates, edits, cancels, approvals and refunds are audited.
- Duplicate patients: same normalized name + DOB + gender blocks saving until the user picks the existing record or gives an override reason (audited). Mobile numbers may be shared and never decide identity alone. UHID format `BR1-000001`, never reused.
- OPD: appointments (15-minute slots, per-doctor setting) plus walk-ins. Check-in creates an encounter and a per-doctor, per-day token. Fee is collected after consultation (invoice is Phase 3). Reception or nurse may enter basic vitals. Signed notes change only by addendum.
- Out of scope for now: ABHA/ABDM, GST, PM-JAY/TPA, SMS/WhatsApp, radiology.
- In-patient (Phase 4): admit an existing patient, assign a free bed, transfer, discharge, with append-only history. One open admission per patient. Reception and doctor admit, nurse transfers, doctor discharges, admin views. A bed is occupied only by the one admission that `beds.occupied_by_admission_id` names (UNIQUE), so two patients can never share a bed even under concurrent requests. Wards and beds are seeded for now (no bed-management screen). Details: docs/inpatient.md.
- Reports, backups and staging (Phase 5): daily reports are counts and totals only (no patient identifiers), admin sees all tables (`reports.view`), billing sees the payments table only (`reports.payments.view`), everyone else is refused; branch-scoped and audited. Backups cover the database plus `.env` (APP_KEY decrypts 2FA secrets) and `storage/app`; a backup counts only after `restore:verify` passes on a restored copy. A staging install (`APP_ENV=staging`, own database and key, synthetic data, 2FA enforced) must pass `docs/STAGING_CHECKLIST.md` before any production deploy, and production deploys need the owner's approval.
