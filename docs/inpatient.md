# In-patient flow (Phase 4)

Admit an existing patient → give a free bed → move to another bed if needed → discharge and free the bed.
All data in the demo is synthetic.

## Screens

| Screen | URL | Who |
|---|---|---|
| Ward and beds (free beds, occupied beds, admitted patients) | `/ward` | `ipd.view`: receptionist, doctor, nurse, admin |
| Admit a patient | `/admissions/create` (optionally `?patient_id=…&bed_id=…`) | `ipd.admit`: receptionist, doctor |
| Admission (history, move bed, discharge) | `/admissions/{id}` | view `ipd.view`; move `ipd.transfer` (nurse); discharge `ipd.discharge` (doctor) |

Every action is checked on the server (route `can:` middleware plus a Gate check with the record, so another branch's
admission is a 404). Hiding a button is cosmetic. The ward screen and each admission view are written to the audit log
as `inpatient.ward.viewed` and `inpatient.admission.viewed`.

## Rules

- The patient must already be registered at the user's branch (UHID is the identity; merged records are refused).
- A patient has at most one open admission. Discharged patients can be admitted again (a new admission).
- A bed must be active (not out of service) and free. Beds belong to a ward of the same branch.
- Attending doctor is optional; if given, it must be an active doctor of the branch.
- A move needs a reason (5–500 characters); a discharge needs a note (5–1000 characters).
- Discharged admissions cannot be moved or discharged again.

## History and audit

`admission_events` is append-only (updates and deletes throw). Each admission has one `admitted` event, any number of
`transferred` events (from-bed, to-bed, reason) and at most one `discharged` event, each with who and when.
The same actions are written to the hash-chained audit log as `inpatient.admitted`, `inpatient.transferred` and
`inpatient.discharged`. Audit metadata holds record IDs only, never patient names or clinical text. The ward screen
and the admission page do show names, as every staff screen does, because they are HTTP pages, not logs.

## Two staff at the same time

The only record of "who is in this bed" is `beds.occupied_by_admission_id`.

1. It has a UNIQUE index, so the database itself refuses a second admission in the same bed. This works on MySQL,
   MariaDB and SQLite (no partial indexes).
2. `admissions.active_patient_id` is UNIQUE too: it equals the patient ID while admitted and is NULL after discharge,
   so the same patient cannot be admitted twice either.
3. Each action runs in one database transaction that locks the rows it needs (`SELECT … FOR UPDATE`) in a fixed order
   (admit: patient → bed; move: admission → both beds by ID; discharge: admission → bed), re-reads them after the
   lock, and checks everything before the first write. The second of two simultaneous requests waits, sees the bed
   is taken and gets a clear message ("That bed was just taken…"). A rare deadlock is retried up to 3 times.
4. A move frees the old bed and takes the new one inside the same transaction. If anything fails (the new bed was
   taken, the history could not be written, the server stopped), everything rolls back and the patient stays in the old bed.

## Not in Phase 4 (kept for Phase 5 or later)

- A screen to add or retire wards and beds (`ipd.beds.manage` exists and the nurse holds it, but there is no screen yet).
  Wards and beds come from `Phase4DemoSeeder` (demo) or are added by a developer.
- In-patient billing (bed charges, deposits), clinical charting, nursing notes, discharge summaries.
- Reporting (bed occupancy over time, length of stay) and deployment work.

## Demo data

`php artisan db:seed --class=Phase4DemoSeeder` (also part of `php artisan db:seed`): General Ward G-01…G-08,
Private Rooms P-01…P-04, ICU ICU-01…ICU-04 (ICU-04 out of service) and four demo patients already admitted
(G-01, G-02, P-01, ICU-01). It refuses to run in production and does nothing if wards already exist.
