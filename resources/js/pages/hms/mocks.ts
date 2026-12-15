/**
 * Synthetic fixtures for the HMS screens (invented names, masked mobiles, fake UHIDs).
 * Used by pages/hms/Preview.vue and as the typed reference for what the backend must send.
 * Not real patient data. Never import this file from production code paths.
 */
import type {
    ConsultationProps,
    DoctorOption,
    DoctorQueueProps,
    OpdDeskProps,
    PatientBrief,
    PatientSearchProps,
    PatientSummary,
    QueueEntry,
    VitalsQueueProps,
    VitalsRecord,
} from '@/types/hms';

const D = '2026-12-15';
const at = (hhmm: string) => `${D}T${hhmm}:00+05:30`;
const NOW = at('10:42');

export const mockDoctors: DoctorOption[] = [
    { id: 'doc-01', name: 'Dr. Meera Iyer', department: 'General Medicine' },
    { id: 'doc-02', name: 'Dr. Arvind Kulkarni', department: 'Orthopaedics' },
    { id: 'doc-03', name: 'Dr. Farhana Sheikh', department: 'Paediatrics' },
];

const brief = (id: string, uhid: string, full_name: string, sex: PatientBrief['sex'], age_label: string): PatientBrief => ({
    id,
    uhid,
    full_name,
    sex,
    age_label,
});

export const mockPatients = {
    lakshmi: brief('pt-231', 'BR1-000231', 'Lakshmi Narayanan', 'female', '36 y'),
    ravi: brief('pt-118', 'BR1-000118', 'Ravi Shankar Pillai', 'male', '58 y'),
    anita: brief('pt-302', 'BR1-000302', 'Anita Deshmukh', 'female', '29 y'),
    kabir: brief('pt-377', 'BR1-000377', 'Kabir Sheikh', 'male', '7 y'),
    sunita: brief('pt-145', 'BR1-000145', 'Sunita Rao', 'female', '64 y'),
    manoj: brief('pt-410', 'BR1-000410', 'Manoj Tiwari', 'male', '41 y'),
    divya: brief('pt-421', 'BR1-000421', 'Divya Menon', 'female', '33 y'),
    imran: brief('pt-433', 'BR1-000433', 'Imran Qureshi', 'male', '47 y'),
};

/* ---------------------------- Patient search ---------------------------- */

const summaries: PatientSummary[] = [
    { ...mockPatients.lakshmi, dob: '1990-04-12', dob_is_approximate: false, mobile_masked: '98XXXX0142', last_visit_on: '2026-11-03' },
    { ...mockPatients.anita, dob: '1997-08-21', dob_is_approximate: false, mobile_masked: '98XXXX0142', last_visit_on: '2026-09-18' },
    { ...mockPatients.kabir, dob: '2019-02-02', dob_is_approximate: false, mobile_masked: '98XXXX0142', last_visit_on: null },
    { ...mockPatients.sunita, dob: null, dob_is_approximate: true, mobile_masked: '90XXXX3377', last_visit_on: '2026-12-01' },
];

export const patientSearchMock: PatientSearchProps = {
    query: '98XXXX0142',
    searched: true,
    results: summaries,
    duplicate_match: {
        patient: summaries[0],
        matched_on: ['name', 'dob', 'sex'],
    },
    prefill: {
        full_name: 'Lakshmi Narayanan',
        sex: 'female',
        dob: '1990-04-12',
        mobile: '9800000142',
    },
    guardian_relations: ['Father', 'Mother', 'Spouse', 'Son', 'Daughter', 'Brother', 'Sister', 'Other'],
    id_types: [
        { value: 'abha', label: 'ABHA number (stored as reference only)' },
        { value: 'driving_licence', label: 'Driving licence' },
        { value: 'voter_id', label: 'Voter ID' },
        { value: 'other', label: 'Other ID' },
    ],
};

/* ------------------------------ Vitals --------------------------------- */

const vitals = (id: string, hhmm: string, by: string, role: VitalsRecord['entered_by']['role'], v: Partial<VitalsRecord>): VitalsRecord => ({
    id,
    recorded_at: at(hhmm),
    entered_by: { name: by, role },
    systolic: null,
    diastolic: null,
    pulse: null,
    temperature_c: null,
    weight_kg: null,
    height_cm: null,
    spo2: null,
    ...v,
});

const nurseAsha = 'Nurse Asha Thomas';

/* ------------------------------ Queues --------------------------------- */

const entry = (
    e: Partial<QueueEntry> & Pick<QueueEntry, 'encounter_id' | 'token' | 'patient' | 'arrived_at' | 'waiting_minutes' | 'status'>,
): QueueEntry => ({
    visit_type: 'new',
    arrival_source: 'appointment',
    appointment_time: null,
    chief_complaint: null,
    vitals: null,
    ...e,
});

const meeraQueue: QueueEntry[] = [
    entry({
        encounter_id: 'enc-9001',
        token: 'T-01',
        patient: mockPatients.ravi,
        visit_type: 'follow_up',
        appointment_time: at('09:30'),
        arrived_at: at('09:24'),
        waiting_minutes: 0,
        status: 'in_consult',
        chief_complaint: 'Diabetes review',
        vitals: vitals('v-1', '09:35', nurseAsha, 'nurse', {
            systolic: 148,
            diastolic: 92,
            pulse: 84,
            temperature_c: 36.8,
            spo2: 97,
            weight_kg: 78.5,
        }),
    }),
    entry({
        encounter_id: 'enc-9002',
        token: 'T-02',
        patient: mockPatients.lakshmi,
        appointment_time: at('09:45'),
        arrived_at: at('09:41'),
        waiting_minutes: 61,
        status: 'waiting',
        chief_complaint: 'Fever for 3 days',
        vitals: vitals('v-2', '09:50', nurseAsha, 'nurse', {
            systolic: 118,
            diastolic: 76,
            pulse: 102,
            temperature_c: 38.4,
            spo2: 98,
            weight_kg: 58,
            height_cm: 158,
        }),
    }),
    entry({
        encounter_id: 'enc-9003',
        token: 'T-03',
        patient: mockPatients.sunita,
        visit_type: 'follow_up',
        appointment_time: at('10:00'),
        arrived_at: at('09:58'),
        waiting_minutes: 44,
        status: 'waiting',
        chief_complaint: 'Knee pain',
        vitals: vitals('v-3', '10:05', 'Reena (Reception)', 'receptionist', { systolic: 132, diastolic: 84, pulse: 76, spo2: 96 }),
    }),
    entry({
        encounter_id: 'enc-9004',
        token: 'T-04',
        patient: mockPatients.manoj,
        arrival_source: 'walk_in',
        arrived_at: at('10:20'),
        waiting_minutes: 22,
        status: 'waiting',
        chief_complaint: 'Cough, breathlessness at night',
        vitals: null,
    }),
    entry({
        encounter_id: 'enc-9005',
        token: 'T-05',
        patient: mockPatients.divya,
        appointment_time: at('10:30'),
        arrived_at: at('10:33'),
        waiting_minutes: 9,
        status: 'waiting',
        vitals: null,
    }),
];

const arvindQueue: QueueEntry[] = [
    entry({
        encounter_id: 'enc-9101',
        token: 'T-01',
        patient: mockPatients.imran,
        appointment_time: at('10:15'),
        arrived_at: at('10:10'),
        waiting_minutes: 0,
        status: 'in_consult',
        chief_complaint: 'Lower back pain',
    }),
    entry({
        encounter_id: 'enc-9102',
        token: 'T-02',
        patient: mockPatients.anita,
        arrival_source: 'walk_in',
        arrived_at: at('10:36'),
        waiting_minutes: 6,
        status: 'waiting',
    }),
];

export const opdDeskMock: OpdDeskProps = {
    date: D,
    generated_at: NOW,
    doctors: mockDoctors,
    selected_doctor_id: 'doc-01',
    appointments: [
        {
            id: 'apt-1',
            slot_start: at('09:30'),
            patient: mockPatients.ravi,
            visit_type: 'follow_up',
            status: 'checked_in',
            is_overdue: false,
            token: 'T-01',
            encounter_id: 'enc-9001',
        },
        {
            id: 'apt-2',
            slot_start: at('09:45'),
            patient: mockPatients.lakshmi,
            visit_type: 'new',
            status: 'checked_in',
            is_overdue: false,
            token: 'T-02',
            encounter_id: 'enc-9002',
        },
        {
            id: 'apt-3',
            slot_start: at('10:00'),
            patient: mockPatients.sunita,
            visit_type: 'follow_up',
            status: 'checked_in',
            is_overdue: false,
            token: 'T-03',
            encounter_id: 'enc-9003',
        },
        {
            id: 'apt-4',
            slot_start: at('10:15'),
            patient: mockPatients.kabir,
            visit_type: 'new',
            status: 'booked',
            is_overdue: true,
            token: null,
            encounter_id: null,
        },
        {
            id: 'apt-5',
            slot_start: at('10:30'),
            patient: mockPatients.divya,
            visit_type: 'new',
            status: 'checked_in',
            is_overdue: false,
            token: 'T-05',
            encounter_id: 'enc-9005',
        },
        {
            id: 'apt-6',
            slot_start: at('10:45'),
            patient: mockPatients.anita,
            visit_type: 'follow_up',
            status: 'booked',
            is_overdue: false,
            token: null,
            encounter_id: null,
        },
        {
            id: 'apt-7',
            slot_start: at('11:00'),
            patient: brief('pt-455', 'BR1-000455', 'Gopal Krishnan', 'male', '52 y'),
            visit_type: 'new',
            status: 'booked',
            is_overdue: false,
            token: null,
            encounter_id: null,
        },
        {
            id: 'apt-8',
            slot_start: at('11:15'),
            patient: brief('pt-460', 'BR1-000460', 'Pooja Nair', 'female', '27 y'),
            visit_type: 'new',
            status: 'no_show',
            is_overdue: false,
            token: null,
            encounter_id: null,
        },
    ],
    queues: [
        { doctor: mockDoctors[0], entries: meeraQueue, summary: { in_consult: 1, waiting: 4, avg_wait_minutes: 34 } },
        { doctor: mockDoctors[1], entries: arvindQueue, summary: { in_consult: 1, waiting: 1, avg_wait_minutes: 6 } },
        { doctor: mockDoctors[2], entries: [], summary: { in_consult: 0, waiting: 0, avg_wait_minutes: null } },
    ],
    reorder_reasons: ['Medical emergency', 'Elderly or unable to wait', 'Doctor requested', 'Token entered in error'],
};

export const doctorQueueMock: DoctorQueueProps = {
    doctor: mockDoctors[0],
    generated_at: NOW,
    queue: meeraQueue,
    polling_interval_seconds: 15,
};

/* ----------------------------- Consultation ---------------------------- */

export const consultationMock: ConsultationProps = {
    encounter: { id: 'enc-9002', token: 'T-02', started_at: at('10:42') },
    patient: {
        ...mockPatients.lakshmi,
        allergies: { state: 'recorded', items: [{ substance: 'Penicillin', reaction: 'Rash and swelling', severity: 'severe' }] },
    },
    doctor: mockDoctors[0],
    vitals: [
        vitals('v-2', '09:50', nurseAsha, 'nurse', {
            systolic: 118,
            diastolic: 76,
            pulse: 102,
            temperature_c: 38.4,
            spo2: 98,
            weight_kg: 58,
            height_cm: 158,
        }),
        vitals('v-0', '09:44', 'Reena (Reception)', 'receptionist', { temperature_c: 38.1 }),
    ],
    past_visits: [
        {
            encounter_id: 'enc-8120',
            visited_on: '2026-11-03',
            doctor_name: 'Dr. Meera Iyer',
            chief_complaint: 'Throat pain and mild fever',
            diagnosis: 'Acute pharyngitis',
        },
        {
            encounter_id: 'enc-7411',
            visited_on: '2026-07-19',
            doctor_name: 'Dr. Meera Iyer',
            chief_complaint: 'Routine check-up',
            diagnosis: 'No abnormality detected',
        },
        {
            encounter_id: 'enc-6002',
            visited_on: '2026-02-08',
            doctor_name: 'Dr. Arvind Kulkarni',
            chief_complaint: 'Wrist sprain',
            diagnosis: 'Mild wrist sprain',
        },
    ],
    note: {
        chief_complaint: 'Fever for 3 days with body ache and headache.',
        clinical_notes: 'Febrile, throat mildly congested. Chest clear. No rash. Advised fluids and rest.',
        diagnosis: '',
        status: 'draft',
        draft_saved_at: at('10:44'),
        signed_at: null,
        signed_by: null,
        addenda: [],
    },
};

/** Variant used by the Preview screen to show the signed (immutable) state. */
export const consultationSignedMock: ConsultationProps = {
    ...consultationMock,
    note: {
        chief_complaint: 'Fever for 3 days with body ache and headache.',
        clinical_notes: 'Febrile, throat mildly congested. Chest clear. No rash. Advised fluids and rest. Review in 3 days if fever persists.',
        diagnosis: 'Viral fever',
        status: 'signed',
        draft_saved_at: at('10:52'),
        signed_at: at('10:55'),
        signed_by: 'Dr. Meera Iyer',
        addenda: [
            { id: 'add-1', added_at: at('11:20'), added_by: 'Dr. Meera Iyer', text: 'Patient called back: reports no rash. No change in plan.' },
        ],
    },
};

/* ------------------------------ Nurse queue ---------------------------- */

export const vitalsQueueMock: VitalsQueueProps = {
    generated_at: NOW,
    queue: [
        {
            encounter_id: 'enc-9004',
            token: 'T-04',
            patient: mockPatients.manoj,
            doctor_name: 'Dr. Meera Iyer',
            arrived_at: at('10:20'),
            waiting_minutes: 22,
        },
        {
            encounter_id: 'enc-9005',
            token: 'T-05',
            patient: mockPatients.divya,
            doctor_name: 'Dr. Meera Iyer',
            arrived_at: at('10:33'),
            waiting_minutes: 9,
        },
        {
            encounter_id: 'enc-9102',
            token: 'T-02',
            patient: mockPatients.anita,
            doctor_name: 'Dr. Arvind Kulkarni',
            arrived_at: at('10:36'),
            waiting_minutes: 6,
        },
        {
            encounter_id: 'enc-9201',
            token: 'T-01',
            patient: mockPatients.kabir,
            doctor_name: 'Dr. Farhana Sheikh',
            arrived_at: at('10:39'),
            waiting_minutes: 3,
        },
    ],
};
