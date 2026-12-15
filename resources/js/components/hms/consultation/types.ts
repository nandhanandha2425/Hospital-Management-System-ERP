/**
 * Props the real consultation and vitals-queue controllers send on top of the base contract in `@/types/hms`.
 * Every addition is optional, so the preview harness (mock data, no `endpoints`) keeps working.
 */
import type { ConsultationNote, ConsultationPatient, DoctorOption, PastVisit, PatientBrief, VitalsQueueEntry, VitalsRecord } from '@/types/hms';

export interface VitalsRecordEx extends VitalsRecord {
    /** The signed-in user entered this and the edit window is still open: a correction edits this row. */
    editable_in_place?: boolean;
    /** ISO time the in-place edit window closes. */
    edit_until?: string | null;
}

export interface VitalsQueueEntryEx extends VitalsQueueEntry {
    /** Current (non-superseded) vitals; null or absent when none were taken yet. */
    vitals?: VitalsRecordEx | null;
}

export interface VitalsQueuePageProps {
    generated_at: string;
    queue: VitalsQueueEntryEx[];
    endpoints?: {
        /** Template: `/encounters/{encounter}/vitals` (POST). */
        save_vitals: string;
        /** Template: `/vitals/{vital}` (PUT). Absent in preview mode. */
        update_vitals?: string;
    };
    breadcrumbs?: Array<{ title: string; href: string }>;
}

export interface ConsultationNoteEx extends ConsultationNote {
    /** Autosave conflict token: send it back with every save. */
    version?: string;
}

export interface ConsultationPageProps {
    encounter: { id: string; token: string; started_at: string };
    patient: ConsultationPatient;
    doctor: DoctorOption;
    vitals: VitalsRecord[];
    past_visits: PastVisit[];
    note: ConsultationNoteEx;
    /** Absent in preview mode: everything is allowed locally. */
    abilities?: { edit: boolean; sign: boolean; add_addendum: boolean };
    endpoints?: { save_draft: string; sign: string; add_addendum: string; queue: string };
    breadcrumbs?: Array<{ title: string; href: string }>;
}

export type { PatientBrief };
