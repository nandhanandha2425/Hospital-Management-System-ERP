/** Props shared with every patient portal page (HandleInertiaRequests::portal). */
export interface PortalShared {
    signed_in: boolean;
    first_name: string | null;
    help_phone: string;
    help_hours: string;
    /** Local testing: codes go to the test SMS inbox instead of a phone. */
    test_sms: boolean;
    flash: string | null;
}

export type PortalPageProps = { portal: PortalShared | null };

/** One of the account's branches and where its patient record stands. */
export interface PortalLink {
    branch: string;
    status: 'active' | 'pending' | 'rejected';
    uhid: string | null;
    name: string | null;
}

export interface PortalAppointment {
    id: string;
    reference: string;
    doctor: string;
    specialty: string;
    branch: string;
    start: string;
    date_label: string;
    time_label: string;
    status: 'booked' | 'checked_in' | 'completed' | 'cancelled' | 'no_show';
    status_label: string;
    visit_type: string;
    booked_online: boolean;
    token: string | null;
}

export interface PortalDoctor {
    id: string;
    name: string;
    specialty: string;
    specialty_id: string | null;
    branch_id: string;
    branch: string;
    earliest: string | null;
    earliest_label: string | null;
}

export interface PortalOption {
    id: string;
    name: string;
}
