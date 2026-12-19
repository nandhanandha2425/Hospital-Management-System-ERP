/**
 * Prop and payload types for the HMS front-desk and clinic screens.
 *
 * Conventions
 * - Ids are opaque strings (never UHID, name or mobile), so URLs never carry patient data.
 * - Timestamps are ISO-8601 strings with an offset (e.g. 2026-12-15T10:30:00+05:30). Dates are YYYY-MM-DD.
 * - `endpoints` objects hold URLs supplied by the server. When omitted (preview mode) the pages run on local
 *   state only and show a "Preview only" notice instead of posting.
 * - All sample data in `pages/hms/mocks.ts` is synthetic.
 */

export type Sex = 'female' | 'male' | 'other';
export type VisitType = 'new' | 'follow_up';
export type StaffRole = 'nurse' | 'receptionist' | 'doctor';

/* ------------------------------------------------------------------ */
/* Shared building blocks                                              */
/* ------------------------------------------------------------------ */

export interface PatientBrief {
    id: string;
    uhid: string; // e.g. BR1-000231
    full_name: string;
    sex: Sex;
    age_label: string; // e.g. "34 y", "8 m", "~45 y" for approximate ages
}

export interface PatientSummary extends PatientBrief {
    dob: string | null; // YYYY-MM-DD, null when only an approximate age is known
    dob_is_approximate: boolean;
    mobile_masked: string; // e.g. 98XXXX0142 (the server never sends the full number in search results)
    last_visit_on: string | null; // YYYY-MM-DD
}

export interface DoctorOption {
    id: string;
    name: string;
    department: string;
    department_id?: string | null;
}

export interface VitalsRecord {
    id: string;
    recorded_at: string;
    entered_by: { name: string; role: StaffRole };
    systolic: number | null; // mmHg
    diastolic: number | null; // mmHg
    pulse: number | null; // beats per minute
    temperature_c: number | null; // degrees Celsius
    weight_kg: number | null;
    height_cm: number | null;
    spo2: number | null; // percent
}

/** Fields the vitals entry form posts (numbers or null when left blank). */
export interface VitalsPayload {
    encounter_id: string;
    systolic: number | null;
    diastolic: number | null;
    pulse: number | null;
    temperature_c: number | null;
    weight_kg: number | null;
    height_cm: number | null;
    spo2: number | null;
}

export type QueueStatus = 'waiting' | 'called' | 'in_consult';

export interface QueueEntry {
    encounter_id: string;
    token: string; // per-doctor, per-day, e.g. T-01
    patient: PatientBrief;
    visit_type: VisitType;
    arrival_source: 'appointment' | 'walk_in';
    appointment_time: string | null; // ISO timestamp of the booked slot, null for walk-ins
    arrived_at: string; // check-in time
    waiting_minutes: number; // server-computed at `generated_at`
    status: QueueStatus;
    chief_complaint: string | null; // reception's one-line reason, optional
    vitals: VitalsRecord | null; // latest vitals for this encounter
}

export interface QueueSummary {
    in_consult: number;
    waiting: number;
    avg_wait_minutes: number | null;
}

/* ------------------------------------------------------------------ */
/* 1. Reception: patient search and registration                       */
/* ------------------------------------------------------------------ */

export interface RegistrationDraft {
    full_name: string;
    sex: Sex | '';
    dob: string; // YYYY-MM-DD or ''
    approx_age_years: string; // digits or ''
    mobile: string; // 10 digit Indian mobile
    guardian_name: string;
    guardian_relation: string;
    id_type: string; // value from `id_types`, '' when none
    id_number: string;
}

export interface DuplicateMatch {
    patient: PatientSummary;
    matched_on: Array<'name' | 'dob' | 'sex' | 'mobile' | 'similar_name' | 'similar_age'>;
    tier?: 'hard' | 'possible';
    source?: 'registration';
}

export interface IdTypeOption {
    value: string;
    label: string;
}

export interface PatientSearchEndpoints {
    /** POST {query}. Responds with an Inertia page (no redirect) so the query never enters the URL. */
    search: string;
    /** POST {full_name, sex, dob}. Partial reload of `duplicate_match` only. */
    check_duplicate: string;
    /** POST RegistrationPayload. */
    register: string;
    /** POST {patient_id}. Selects an existing patient and continues (e.g. to booking). */
    select_patient: string;
}

export interface RegistrationPayload extends RegistrationDraft {
    /** Present only when the user resolved a duplicate warning with "Not the same person". Audited server-side. */
    duplicate_override_reason?: string;
    duplicate_of_patient_id?: string;
}

export interface PatientSearchProps {
    query: string;
    searched: boolean; // true after a search ran, so "no results" can be told apart from "not searched yet"
    results: PatientSummary[];
    duplicate_match: DuplicateMatch | null;
    prefill: Partial<RegistrationDraft> | null; // e.g. old input after a validation failure
    patient?: PatientSummary | null;
    status?: string | null;
    can_register?: boolean;
    guardian_relations: string[];
    id_types: IdTypeOption[];
    endpoints?: PatientSearchEndpoints;
    breadcrumbs?: Array<{ title: string; href: string }>;
}

/* ------------------------------------------------------------------ */
/* 2. Reception: OPD desk                                              */
/* ------------------------------------------------------------------ */

export type AppointmentStatus = 'booked' | 'checked_in' | 'no_show';

export interface AppointmentRow {
    id: string;
    slot_start: string; // ISO timestamp
    patient: PatientBrief;
    visit_type: VisitType;
    status: AppointmentStatus;
    /** Booked, slot passed by more than the grace period: the UI shows the "No-show?" pill. */
    is_overdue: boolean;
    /** ISO timestamp. The server refuses check-in before this moment. Optional so older mocks still type-check. */
    check_in_opens_at?: string;
    token: string | null; // set once checked in
    encounter_id: string | null;
    /** Booked by the patient on the patient portal. */
    booked_online?: boolean;
}

export interface DoctorQueue {
    doctor: DoctorOption;
    entries: QueueEntry[]; // ordered by `position`, token order unless reordered
    summary: QueueSummary;
}

export interface ReorderPayload {
    encounter_id: string;
    direction: 'up' | 'down';
    reason: string; // required, min 5 characters, audited
}

export interface OpdDeskEndpoints {
    /** POST {doctor_id}. Partial reload of appointments + queues (the doctor id is opaque, never a name). */
    select_doctor: string;
    /** POST to the {appointment} template. Creates the encounter and token. */
    check_in: string;
    /** POST to the {appointment} template. */
    mark_no_show: string;
    /** POST to the {encounter} template with direction and reason. */
    reorder: string;
    cancel?: string;
    /** Visit targets (Inertia visits). */
    walk_in: string;
    book_appointment: string;
}

export interface OpdDeskProps {
    date: string; // YYYY-MM-DD
    generated_at: string;
    doctors: DoctorOption[];
    selected_doctor_id: string;
    appointments: AppointmentRow[];
    queues: DoctorQueue[];
    reorder_reasons: string[]; // suggestion chips, free text still allowed
    polling_interval_seconds?: number;
    notice?: string | null;
    can?: { check_in: boolean; manage_queue: boolean; mark_no_show: boolean; book_appointment: boolean };
    endpoints?: OpdDeskEndpoints;
    breadcrumbs?: Array<{ title: string; href: string }>;
}

/* ------------------------------------------------------------------ */
/* 3. Doctor: queue                                                    */
/* ------------------------------------------------------------------ */

export interface DoctorQueueEndpoints {
    /** POST to the {encounter} template to call the patient in. */
    call_in: string;
    /** POST to the {encounter} template to open or resume a consultation. */
    open: string;
}

export interface DoctorQueueProps {
    doctor: DoctorOption;
    generated_at: string;
    queue: QueueEntry[]; // only this doctor's checked-in patients, ordered by position
    polling_interval_seconds?: number; // default 15, 0 disables polling
    notice?: string | null;
    endpoints?: DoctorQueueEndpoints;
    breadcrumbs?: Array<{ title: string; href: string }>;
}

/* ------------------------------------------------------------------ */
/* 4. Doctor: consultation                                             */
/* ------------------------------------------------------------------ */

export interface AllergyItem {
    substance: string;
    reaction: string | null;
    severity: 'mild' | 'moderate' | 'severe';
}

export type AllergyStatus = { state: 'recorded'; items: AllergyItem[] } | { state: 'none_known' } | { state: 'not_assessed' };

export interface PastVisit {
    encounter_id: string;
    visited_on: string; // YYYY-MM-DD
    doctor_name: string;
    chief_complaint: string;
    diagnosis: string;
}

export interface NoteAddendum {
    id: string;
    added_at: string;
    added_by: string;
    text: string;
}

export interface ConsultationNote {
    chief_complaint: string;
    clinical_notes: string;
    diagnosis: string;
    status: 'draft' | 'signed';
    draft_saved_at: string | null;
    signed_at: string | null;
    signed_by: string | null;
    addenda: NoteAddendum[];
}

export interface ConsultationPatient extends PatientBrief {
    allergies: AllergyStatus;
}

export interface ConsultationDraftPayload {
    encounter_id: string;
    chief_complaint: string;
    clinical_notes: string;
    diagnosis: string;
}

export interface ConsultationEndpoints {
    /** PUT ConsultationDraftPayload (autosave, debounced). Partial reload of `note`. */
    save_draft: string;
    /** POST ConsultationDraftPayload. Signs and completes. Server rejects further edits (immutable). */
    sign: string;
    /** POST {encounter_id, text}. Only allowed after signing. */
    add_addendum: string;
    /** Visit target back to the queue. */
    queue: string;
}

export interface ConsultationProps {
    encounter: { id: string; token: string; started_at: string };
    patient: ConsultationPatient;
    doctor: DoctorOption;
    vitals: VitalsRecord[]; // newest first
    past_visits: PastVisit[]; // newest first
    note: ConsultationNote;
    endpoints?: ConsultationEndpoints;
    breadcrumbs?: Array<{ title: string; href: string }>;
}

/* ------------------------------------------------------------------ */
/* 5. Nurse: vitals queue                                              */
/* ------------------------------------------------------------------ */

export interface VitalsQueueEntry {
    encounter_id: string;
    token: string;
    patient: PatientBrief;
    doctor_name: string;
    arrived_at: string;
    waiting_minutes: number;
}

export interface VitalsQueueEndpoints {
    /** POST VitalsPayload. Server re-validates the ranges. */
    save_vitals: string;
}

export interface VitalsQueueProps {
    generated_at: string;
    queue: VitalsQueueEntry[];
    endpoints?: VitalsQueueEndpoints;
    breadcrumbs?: Array<{ title: string; href: string }>;
}
