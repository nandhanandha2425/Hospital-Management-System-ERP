/** Shapes of the inpatient screens' props (see App\Services\Inpatient\WardPresenter). */

export interface InpatientPatient {
    id: number;
    uhid: string;
    name: string;
    gender?: string | null;
    age_label?: string | null;
}

export type BedState = 'available' | 'occupied' | 'out_of_service';

export interface WardBed {
    id: number;
    code: string;
    state: BedState;
    admission_id: number | null;
    patient: InpatientPatient | null;
}

export interface WardView {
    id: number;
    name: string;
    beds: WardBed[];
}

export interface AdmissionRow {
    id: number;
    status: 'admitted' | 'discharged';
    patient: InpatientPatient;
    ward_name: string | null;
    bed_code: string | null;
    admitted_at: string;
    days: number;
    attending_doctor: string | null;
}

export interface FreeBed {
    id: number;
    code: string;
    ward_id: number;
    ward_name: string;
}

export interface AdmissionEventRow {
    id: number;
    type: 'admitted' | 'transferred' | 'discharged';
    from_bed: string | null;
    to_bed: string | null;
    reason: string | null;
    by: string | null;
    at: string;
}

/** Free beds grouped by ward name, for a <select> with <optgroup>s. */
export function groupBeds(beds: FreeBed[]): Array<{ ward: string; beds: FreeBed[] }> {
    const groups = new Map<string, FreeBed[]>();
    for (const bed of beds) groups.set(bed.ward_name, [...(groups.get(bed.ward_name) ?? []), bed]);
    return [...groups].map(([ward, list]) => ({ ward, beds: list }));
}
