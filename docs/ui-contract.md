# HMS UI contract (frontend to backend)

The exact TypeScript prop types live in `resources/js/types/hms.ts`; this file summarises them per page and lists what the
backend must provide. Mock data: `resources/js/pages/hms/mocks.ts` (synthetic only).

## Conventions

- Inertia component names (under `resources/js/pages/`): `hms/reception/PatientSearch`, `hms/reception/OpdDesk`,
  `hms/doctor/Queue`, `hms/doctor/Consultation`, `hms/nurse/VitalsQueue`. Preview harness: `hms/Preview` with prop
  `screen` (`patient-search | opd-desk | doctor-queue | consultation | consultation-signed | vitals-queue`); expose it only on a
  local/dev route, never in production.
- Ids (`patient.id`, `encounter_id`, `appointment_id`, `doctor.id`) are opaque strings. Names, mobiles and UHIDs never appear
  in URLs, page titles or console output. Page titles are static ("My queue", "Consultation" ...).
- Searches and checks are **POST** requests whose body carries the query. The response is an Inertia page response (HTTP 200,
  no redirect) for partial-reload endpoints, or a redirect back for writes.
- `endpoints` is optional on every page. When absent the page runs in preview mode (local state, "Preview only" notice). The
  backend must always supply it.
- Timestamps: ISO-8601 with offset (`2026-12-15T10:30:00+05:30`), rendered in Asia/Kolkata. Dates: `YYYY-MM-DD`.
- Validation errors: standard Laravel 422 via Inertia (`errors` bag keyed by field name). Pages show them next to the field.
- The server is authoritative for every rule below; the UI checks are conveniences. Permissions are enforced server-side.
- `breadcrumbs?: {title, href}[]` is optional on every page.

## Shared types

```ts
type Sex = 'female' | 'male' | 'other';
type VisitType = 'new' | 'follow_up';
type StaffRole = 'nurse' | 'receptionist' | 'doctor';
type QueueStatus = 'waiting' | 'called' | 'in_consult';

interface PatientBrief { id: string; uhid: string; full_name: string; sex: Sex; age_label: string }
interface PatientSummary extends PatientBrief {
    dob: string | null; dob_is_approximate: boolean; mobile_masked: string; last_visit_on: string | null;
}
interface DoctorOption { id: string; name: string; department: string }
interface VitalsRecord {
    id: string; recorded_at: string; entered_by: { name: string; role: StaffRole };
    systolic: number | null; diastolic: number | null; pulse: number | null; temperature_c: number | null;
    weight_kg: number | null; height_cm: number | null; spo2: number | null;
}
interface QueueEntry {
    encounter_id: string; token: string; patient: PatientBrief; visit_type: VisitType;
    arrival_source: 'appointment' | 'walk_in'; appointment_time: string | null; arrived_at: string;
    waiting_minutes: number; status: QueueStatus; chief_complaint: string | null; vitals: VitalsRecord | null;
}
interface QueueSummary { in_consult: number; waiting: number; avg_wait_minutes: number | null }
```

`mobile_masked` is `98XXXX0142` (first 2 and last 4 digits). Search results must never include the full number.
`age_label` is pre-formatted ("36 y", "8 m", "~45 y").

## 1. `hms/reception/PatientSearch` (permission e.g. `patients.search`, `patients.create`)

```ts
interface PatientSearchProps {
    query: string; searched: boolean; results: PatientSummary[];
    duplicate_match: { patient: PatientSummary; matched_on: Array<'name' | 'dob' | 'sex'> } | null;
    prefill: Partial<RegistrationDraft> | null;      // old input after a validation failure
    guardian_relations: string[]; id_types: { value: string; label: string }[];
    endpoints?: { search: string; check_duplicate: string; register: string; select_patient: string };
    breadcrumbs?: { title: string; href: string }[];
}
```

| Action | Request | Expected response |
| --- | --- | --- |
| Search | `POST endpoints.search` `{query}` (min 3 chars) | Inertia page with `query`, `searched: true`, `results` (partial reload of those 3 props). Audit nothing sensitive; do not log the query. |
| Duplicate check | `POST endpoints.check_duplicate` `{full_name, sex, dob}` fired 500 ms after all three are filled | Partial reload of `duplicate_match` (null when none). Match on normalized name + DOB + gender only, never on mobile. |
| Use existing | `POST endpoints.select_patient` `{patient_id}` | Redirect to the next step for that patient. |
| Select (result card) | same as above | same |
| Save | `POST endpoints.register` `RegistrationPayload` | Redirect on success. Fields: `full_name, sex, dob, approx_age_years, mobile, guardian_name, guardian_relation, id_type, id_number`, plus `duplicate_override_reason` and `duplicate_of_patient_id` only when overridden. |

Server rules the UI relies on: re-run the duplicate check on `register` and reject (422 with `duplicate_match`) unless an
override reason (min 10 chars) is supplied; audit the override. Guardian name and relation are required for patients under
18. A date of birth is optional only when `approx_age_years` is given (duplicate check then cannot run). Mobile: 10 digits,
starts 6 to 9. The UI blocks Save while a duplicate is unresolved or a check is in flight.

## 2. `hms/reception/OpdDesk` (`opd.appointments.view`, `opd.checkin`, `opd.queue.reorder`)

```ts
interface OpdDeskProps {
    date: string; generated_at: string; doctors: DoctorOption[]; selected_doctor_id: string;
    appointments: AppointmentRow[]; queues: DoctorQueue[]; reorder_reasons: string[];
    endpoints?: { select_doctor: string; check_in: string; mark_no_show: string; reorder: string; walk_in: string; book_appointment: string };
    breadcrumbs?: { title: string; href: string }[];
}
interface AppointmentRow {
    id: string; slot_start: string; patient: PatientBrief; visit_type: VisitType;
    status: 'booked' | 'checked_in' | 'no_show'; is_overdue: boolean; token: string | null; encounter_id: string | null;
}
interface DoctorQueue { doctor: DoctorOption; entries: QueueEntry[]; summary: QueueSummary }
```

| Action | Request | Expected response |
| --- | --- | --- |
| Change doctor | `POST select_doctor` `{doctor_id}` | Partial reload `appointments, selected_doctor_id, queues`. |
| Check in | `POST check_in` `{appointment_id}` | Creates the encounter and per-doctor, per-day token (T-01...), then back with refreshed props. |
| Mark no-show | `POST mark_no_show` `{appointment_id}` | Back with refreshed props. |
| Reorder | `POST reorder` `{encounter_id, direction: 'up'\|'down', reason}` | Moves one step among `waiting` entries. Reason required (min 5 chars), audited. Reject for non-waiting entries. |
| + Walk-in / + Book appointment | Inertia visit to `walk_in` / `book_appointment` (GET pages, not built yet) | n/a |

`is_overdue` = booked and slot passed by the grace period (backend defines it; the UI shows the "No-show?" pill).
`entries` must arrive in queue order (token order unless reordered). `summary.avg_wait_minutes` is over today's waiting patients.

## 3. `hms/doctor/Queue` (`opd.queue.view`; only the logged-in doctor's patients)

```ts
interface DoctorQueueProps {
    doctor: DoctorOption; generated_at: string; queue: QueueEntry[];
    polling_interval_seconds?: number;   // default 15, 0 disables
    endpoints?: { call_in: string; open: string };   // open is a template: ".../{encounter}"
    breadcrumbs?: { title: string; href: string }[];
}
```

- Polling: the page calls Inertia `router.reload({ only: ['queue', 'generated_at'] })` on its own URL every
  `polling_interval_seconds` (paused while the tab is hidden, refreshed when visible again). The controller must support partial
  reloads and should make `queue` and `generated_at` cheap or lazy (`Inertia::optional`/closure). No websockets.
- Call in: `POST call_in` `{encounter_id}` sets status `called`.
- Open: Inertia visit to `endpoints.open` with `{encounter}` replaced by `encodeURIComponent(encounter_id)`. Opening a chart must be audited.
- Include only this doctor's checked-in encounters for today.

## 4. `hms/doctor/Consultation` (`consult.view`, `consult.write`, `consult.sign`)

```ts
interface ConsultationProps {
    encounter: { id: string; token: string; started_at: string };
    patient: PatientBrief & { allergies: { state: 'recorded'; items: { substance: string; reaction: string | null; severity: 'mild'|'moderate'|'severe' }[] } | { state: 'none_known' } | { state: 'not_assessed' } };
    doctor: DoctorOption; vitals: VitalsRecord[];          // newest first
    past_visits: { encounter_id: string; visited_on: string; doctor_name: string; chief_complaint: string; diagnosis: string }[];
    note: { chief_complaint: string; clinical_notes: string; diagnosis: string; status: 'draft' | 'signed';
            draft_saved_at: string | null; signed_at: string | null; signed_by: string | null;
            addenda: { id: string; added_at: string; added_by: string; text: string }[] };
    endpoints?: { save_draft: string; sign: string; add_addendum: string; queue: string };
    breadcrumbs?: { title: string; href: string }[];
}
```

| Action | Request | Expected response |
| --- | --- | --- |
| Autosave draft | `PUT save_draft` `{encounter_id, chief_complaint, clinical_notes, diagnosis}` 1.5 s after the last keystroke | Back with `note` reloaded (`draft_saved_at` set). The UI keeps the typed text and only reads the timestamp. Reject with 409/422 if already signed. |
| Sign & complete | `POST sign` same payload | Requires non-empty chief complaint and diagnosis. Persists, locks the note, marks the encounter complete, back with `note.status = 'signed'`. |
| Add addendum | `POST add_addendum` `{encounter_id, text}` (min 5 chars) | Only allowed when signed. Append-only, audited. |
| Back to queue | Inertia visit to `endpoints.queue` | n/a |

Signed notes are immutable server-side. Prescribe and Lab order buttons are disabled placeholders (Phase 2); no endpoints.
Page load is a chart open and must be audited. Never include note text in logs or the audit `reason`.

## 5. `hms/nurse/VitalsQueue` (`vitals.enter`)

```ts
interface VitalsQueueProps {
    generated_at: string; queue: VitalsQueueEntry[]; endpoints?: { save_vitals: string }; breadcrumbs?: { title: string; href: string }[];
}
interface VitalsQueueEntry { encounter_id: string; token: string; patient: PatientBrief; doctor_name: string; arrived_at: string; waiting_minutes: number }
```

- Save: `POST save_vitals` `{encounter_id, systolic, diastolic, pulse, temperature_c, weight_kg, height_cm, spo2}` (numbers or null).
  Record `entered_by` and time from the session user. Back with the patient removed from `queue`.
- `queue` = checked-in encounters today without vitals, longest wait first.
- Validation the server must repeat (hard limits reject; "usual range" is advisory only in the UI):

| Field | Reject outside | UI warns outside |
| --- | --- | --- |
| Systolic (mmHg) | 50 to 260 | 90 to 140 |
| Diastolic (mmHg) | 30 to 160, and below systolic | 60 to 90 |
| Pulse (bpm) | 20 to 250 | 60 to 100 |
| Temperature (deg C) | 30 to 45 | 36.1 to 37.5 |
| SpO2 (%) | 50 to 100 | below 95 |
| Weight (kg) | 0.3 to 400 | none |
| Height (cm) | 30 to 250 | none |

BP needs both numbers or neither; at least one reading is required.

## Open questions for the backend

1. Temperature unit: UI uses Celsius. Many Indian clinics record Fahrenheit; confirm.
2. Reference ranges are adult only; paediatric ranges (the registry has minors) are not defined yet.
3. ABHA: DECISIONS lists ABDM as out of scope, so the form offers ABHA as a stored reference only. Confirm or remove the option.
4. The no-show grace period and who may mark a no-show.
5. After "Use existing record" and after registration: which screen follows (booking, walk-in)? The UI only posts and lets the server redirect.
6. "Call in" semantics (status `called` visible to the waiting-room display?) and whether `called` is cleared automatically.
7. Sidebar navigation entries for these pages were not added (outside the allowed paths).
8. Allergy data source: no allergy model exists yet in the decisions; the type allows `not_assessed`.
