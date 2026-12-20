/** Props and JSON shapes for the lab results screens (docs/lab-results.md). Ids are opaque strings. */
import type { PatientBrief } from '@/types/hms';

export type LabFlag = 'normal' | 'low' | 'high' | 'critical_low' | 'critical_high' | 'abnormal';
export type LabResultStatus = 'entered' | 'approved' | 'returned' | 'superseded';

export interface LabResultVersion {
    id: string;
    version: number;
    status: LabResultStatus;
    value: string;
    unit: string | null;
    ref_range: string | null;
    flag: LabFlag;
    flag_label: string;
    critical: boolean;
    comment: string | null;
    amended: boolean;
    amend_reason: string | null;
    entered_by: string | null;
    entered_at: string | null;
    approved_by: string | null;
    approved_at: string | null;
    /** Who released this version to the patient portal, and when (null until released). */
    released_by: string | null;
    released_at: string | null;
    returned_by: string | null;
    returned_at: string | null;
    return_reason: string | null;
}

export interface LabItemBrief {
    item_id: string;
    test_code: string;
    test_name: string;
    specimen: string | null;
    accession_no: string | null;
    status: string;
    priority: 'routine' | 'urgent';
    ordered_at: string | null;
    ordered_by: string | null;
    show_url: string;
}

/** Doctor view: the current APPROVED version only. */
export interface ClinicianLabItem extends LabItemBrief {
    correction_pending: boolean;
    viewed: boolean;
    result: LabResultVersion;
    /** Released to the patient portal (only released results reach the patient). */
    released: boolean;
    /** True only for the treating doctor, while this version can still be released. */
    can_release: boolean;
    release_url: string | null;
}

/** A row of the doctor's results inbox (hms/lab/MyResults). */
export interface InboxRow extends ClinicianLabItem {
    patient: PatientBrief;
}

/** Lab staff view: every version, newest first. */
export interface LaboratoryLabItem extends LabItemBrief {
    versions: LabResultVersion[];
}

export type ForEncounterResponse =
    | { view: 'clinician'; results: ClinicianLabItem[]; pending_count: number }
    | { view: 'laboratory'; results: LaboratoryLabItem[]; pending_count: number };

export interface TestBrief {
    unit: string | null;
    ref_range: string | null;
    is_numeric: boolean;
}

export interface EntryItem extends LabItemBrief {
    patient: PatientBrief;
    received_at: string | null;
    test: TestBrief | null;
    returned: { version: number; value: string; reason: string | null; returned_by: string | null; returned_at: string | null } | null;
    store_url: string;
}

export interface ApprovalRow extends LabItemBrief {
    patient: PatientBrief;
    result: LabResultVersion;
    entered_by_me: boolean;
    can_approve: boolean;
    previous: LabResultVersion | null;
    approve_url: string;
    return_url: string;
}

export type ResultShowProps =
    | { view: 'clinician'; patient: PatientBrief; item: ClinicianLabItem; breadcrumbs?: Array<{ title: string; href: string }> }
    | {
          view: 'laboratory';
          patient: PatientBrief;
          item: LaboratoryLabItem;
          test: TestBrief | null;
          amend_url: string | null;
          breadcrumbs?: Array<{ title: string; href: string }>;
      };
