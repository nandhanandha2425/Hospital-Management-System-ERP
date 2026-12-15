# Phase 1 schema: patients, scheduling, OPD encounters

The shared database contract for Phase 1. Behaviour (services, controllers, UI) is built on top of it by separate owners and must not need to change these migrations. Locked rules are in `docs/DECISIONS.md`; branch scope is in `docs/rbac.md`.

Migrations: `2026_12_16_000100_create_patients_tables`, `..._000200_create_scheduling_tables`, `..._000300_create_encounter_tables`. All are portable to MySQL 8, MariaDB and SQLite: plain columns, no JSON, no DB enums, no partial or functional indexes. All timestamps and datetimes are UTC.

## Conventions

- Every domain table has `branch_id` (FK `branches`).
- Every foreign key is `RESTRICT` on delete. Nothing is cascade-deleted, and clinical rows are never deleted at all.
- Status and type columns are plain strings cast to backed enums in `app/Enums` (`Gender`, `VisitType`, `AppointmentStatus`, `EncounterType`, `EncounterSource`, `EncounterStatus`, `FeeStatus`, `ConsultationStatus`). Add a case in the enum, not a migration.
- Models with `BelongsToBranch` (branch scope, 404 across branches): `Patient`, `DoctorSchedule`, `Appointment`, `Encounter`, `Vital`, `Consultation`, `ConsultationAddendum`. `UhidCounter` and `TokenCounter` are system counters and are deliberately NOT scoped: the owning service must filter by `branch_id` / `doctor_id` itself and runs inside a transaction with `lockForUpdate()`.
- Models use explicit `$fillable` (no `$guarded = []`).
- `encrypted` cast: `patients.abha_id`, `appointments.notes`, `consultations.notes`. Encrypted values cannot be searched, filtered, sorted or indexed. Their columns are `text`/`longText` because ciphertext is longer than the plaintext. `chief_complaint` and `diagnosis` are clear text (reporting needs them): never log them or put them in audit metadata.
- Factories (`Patient::factory()` etc.) produce SYNTHETIC data only: invented names, mobiles `90000xxxxx`, UHIDs `BR1-000123`. Related rows share the branch of the parent (`->create(['branch_id' => $b->id])` cascades to patient, staff users and so on).

## ERD

```mermaid
erDiagram
    branches ||--o{ patients : has
    branches ||--|| uhid_counters : "one per branch"
    users ||--o{ patients : created_by
    patients |o--o{ patients : "duplicate_of / merged_into"
    patients ||--o{ appointments : books
    users ||--o{ doctor_schedules : doctor
    users ||--o{ appointments : doctor
    appointments |o--o| encounters : "checked in as"
    patients ||--o{ encounters : visits
    users ||--o{ encounters : doctor
    users ||--o{ token_counters : doctor
    encounters ||--o{ vitals : has
    vitals |o--o| vitals : "superseded_by"
    encounters ||--o| consultations : has
    consultations ||--o{ consultation_addenda : "corrected by"
    users ||--o{ consultation_addenda : author
```

## Tables

### `patients`
The registry. Never soft- or hard-deleted; duplicates are linked, merges point at the survivor.
- `uhid` unique, `BR1-000231`, never reused.
- `name_normalized` (indexed), `name_phonetic` (indexed), composite index `(name_normalized, dob, gender)` for the duplicate check.
- `dob` or `age_years_approx` is required: enforced in the app, not the DB.
- `dedup_key` char(64) UNIQUE NULLABLE: `sha256(branch|name_normalized|dob|gender|mobile)`. NULL when dob is unknown or a duplicate override was approved (multiple NULLs are allowed by MySQL, MariaDB and SQLite).
- `duplicate_of_patient_id` + `duplicate_override_reason`: set when saving was allowed over a probable duplicate. `merged_into_id`: set on the losing record of a merge.
- `mobile` is indexed but NOT unique: families share numbers and mobile never decides identity alone.
- `abha_id` encrypted, hidden from serialisation (as is `dedup_key`).

### `uhid_counters`
One row per branch (`branch_id` unique), `last_number`. The UHID service locks the row, increments, formats `{branch.code}-{number:06}`.

### `doctor_schedules`
A weekly window per doctor: `weekday` 0 (Sunday) to 6, `start_time`/`end_time`, `slot_minutes` (default 15), optional `valid_from`/`valid_to`, `is_active`. Several rows per doctor and weekday are allowed (split sessions). Overlap rules are application logic.

### `appointments`
`slot_start`/`slot_end`, `visit_type` (new|follow_up), `status` (booked|checked_in|cancelled|no_show|completed).
- `slot_lock` string UNIQUE NULLABLE = `"{doctor_id}|{slot_start}"` (slot_start as `Y-m-d H:i:s` UTC) while the appointment is active (booked, checked_in, completed). The scheduling service sets it NULL on cancel and no-show. A duplicate insert fails on the unique index: this is the portable double-booking guard (no partial index needed).
- `cancelled_at`, `cancelled_by`, `cancel_reason`. `notes`: short, non-clinical, encrypted.
- Indexes `(doctor_id, slot_start)`, `(patient_id)`.

### `encounters`
Created at check-in (from an appointment or a walk-in).
- `appointment_id` UNIQUE NULLABLE: at most one encounter per appointment.
- `UNIQUE (doctor_id, token_date, token_no)`: tokens are unique per doctor per day. Index `(doctor_id, token_date, status)` serves the queue.
- `queue_priority` (default 0, higher is served first) plus `queue_reorder_reason` for reorder or emergency bumps.
- Lifecycle timestamps: `checked_in_at`, `called_at`, `started_at`, `completed_at`, `cancelled_at` + `cancel_reason`.
- `fee_status` pending|waived|paid (fee is collected after consultation; invoices are Phase 3). `type` defaults to `OPD`.

### `token_counters`
Per doctor per day (`UNIQUE (doctor_id, token_date)`), `last_no`. The check-in service row-locks it, increments and copies the number to `encounters.token_no`. Carries `branch_id` like every domain table.

### `vitals`
One reading set per row. Corrections INSERT a new row and set the old row's `superseded_by_id` to it; old rows are never overwritten or deleted. The current reading is the row with `superseded_by_id IS NULL`. Units: BP mmHg, pulse bpm, `temperature_c` (4,1), `weight_kg` (5,2), `height_cm` (5,1), `spo2` percent. All values are optional.

### `consultations`
At most one per encounter (`encounter_id` unique). `status` draft|signed, `signed_at`, `signed_by`. `notes` is encrypted (not searchable).

### `consultation_addenda`
Dated corrections added to a signed consultation. Has `created_at` only (no `updated_at`).

## Invariants

| Invariant | Enforced by |
| --- | --- |
| UHID unique, never reused | unique index; service uses `uhid_counters` |
| Same normalised name + dob + gender + mobile in a branch cannot be saved twice | `patients.dedup_key` UNIQUE; service must set it (NULL only for unknown dob or an approved, audited override) |
| One appointment per doctor per slot while active | `appointments.slot_lock` UNIQUE |
| One encounter per appointment | `encounters.appointment_id` UNIQUE |
| Unique token per doctor per day | `encounters (doctor_id, token_date, token_no)` UNIQUE, `token_counters` UNIQUE |
| One consultation per encounter | `consultations.encounter_id` UNIQUE |
| Signed consultation is immutable; changes go through addenda | `Consultation` model events throw `App\Models\Exceptions\ImmutableRecordException` on update or delete of a signed row (including re-opening as draft) |
| Addenda are append-only | `ConsultationAddendum` throws `ImmutableRecordException` on update and delete; no `updated_at` |
| Vitals corrections keep history | convention: insert new row + `superseded_by_id` |
| No clinical data deleted | all FKs RESTRICT, no soft deletes, no cascade |

Model-level guards run on Eloquent events. Raw query-builder writes (`Model::query()->update()`, `DB::table()`) bypass them, so do not use those on `consultations` or `consultation_addenda`. Signing: update `status` to `signed` with `signed_by` (`signed_at` is stamped automatically if absent). Rules not in the DB and left to the services: addenda only on signed consultations, valid status transitions, `dob`/`age_years_approx` required, `slot_end > slot_start`, schedule overlaps, `token_no` allocation, and that related rows share a branch.

## Who owns what

| Owner | Writes | Notes |
| --- | --- | --- |
| Patients service | `patients.uhid`, `name_normalized`, `name_phonetic`, `dedup_key`, `duplicate_*`, `merged_into_id`; `uhid_counters` | Audit `patient.duplicate_override` with the reason |
| Scheduling | `doctor_schedules`; `appointments` incl. `slot_lock`, cancel fields | Sets `slot_lock` on booking, NULLs it on cancel/no-show. Moves status to `checked_in` together with check-in |
| Check-in / queue | `token_counters`; `encounters` incl. token, `status`, `queue_priority`, lifecycle timestamps, `fee_status` | Allocates tokens under a row lock in one transaction with the encounter insert |
| Vitals / consultation (clinical) | `vitals`, `consultations`, `consultation_addenda` | Sign via status update; later changes only by addendum |

Audit (see `docs/audit-and-logging.md`): chart opens, creates, edits, cancels and approvals are audited by the services, using record IDs only, never names, mobiles or clinical text.

## Deviations from the brief

- `token_counters` also has `branch_id` (FK, NOT NULL), because every domain table carries one and a doctor can work at more than one branch. Uniqueness stays `(doctor_id, token_date)` as specified.
- `patients.abha_id` and `appointments.notes` are `text` rather than `string`, because the `encrypted` cast stores long ciphertext.
- `uhid_counters` and `token_counters` have `id` and timestamps in addition to the specified columns.
