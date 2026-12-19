/** Types for the scheduling pages. Ids are opaque strings; dates are YYYY-MM-DD; instants are ISO-8601 with offset. */

export type VisitType = 'new' | 'follow_up';
export type SlotStatus = 'free' | 'taken' | 'past';
export type AppointmentStatus = 'booked' | 'checked_in' | 'cancelled' | 'no_show' | 'completed';

export interface DoctorOption {
    id: string;
    name: string;
    department: string;
    /** Id of the doctor's specialty, or null when none is assigned yet. */
    department_id?: string | null;
}

export interface SlotView {
    start: string;
    end: string;
    status: SlotStatus;
}

/** One result of GET /patients/search. Only these fields are used; mobile is already masked by the server. */
export interface PatientOption {
    id: string | number;
    uhid: string;
    name: string;
    gender?: string | null;
    age?: string | number | null;
    dob?: string | null;
    mobile_masked?: string | null;
}

export interface AppointmentRow {
    id: string;
    slot_start: string;
    slot_end: string;
    patient: { id: string; uhid: string; full_name: string; sex: string; age_label: string };
    doctor: { id: string; name: string };
    visit_type: VisitType;
    status: AppointmentStatus;
    is_overdue: boolean;
    /** Booked by the patient on the patient portal. */
    booked_online?: boolean;
}

export interface BookAppointmentProps {
    date: string;
    today: string;
    max_date: string;
    timezone: string;
    doctor_id: string;
    doctors: DoctorOption[];
    appointments: AppointmentRow[];
    patient?: PatientOption | null;
    no_show_grace_minutes: number;
    status?: string | null;
    endpoints: {
        list: string;
        slots: string;
        book: string;
        /** Templates containing "{appointment}". */
        cancel: string;
        reschedule: string;
        no_show: string;
        patient_search: string;
    };
}

export interface ScheduleWindow {
    id: string;
    doctor_id: string;
    /** 0 = Sunday ... 6 = Saturday */
    weekday: number;
    start_time: string;
    end_time: string;
    slot_minutes: number;
    valid_from: string | null;
    valid_to: string | null;
    is_active: boolean;
}

export interface DoctorSchedulesProps {
    doctors: DoctorOption[];
    schedules: ScheduleWindow[];
    status?: string | null;
    endpoints: {
        store: string;
        /** Templates containing "{schedule}". */
        update: string;
        deactivate: string;
    };
}
