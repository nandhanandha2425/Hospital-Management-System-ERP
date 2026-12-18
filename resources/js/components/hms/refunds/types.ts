/** Shapes served by App\Services\Billing\RefundPages and OutstandingReport. Ids are strings; money is integer paise. */

export type RefundStatus = 'requested' | 'approved' | 'rejected';

export type RefundRow = {
    id: string;
    amount_paise: number;
    reason: string;
    status: RefundStatus;
    requested_by: string | null;
    requested_by_me: boolean;
    requested_at: string;
    decided_by: string | null;
    decided_at: string | null;
    decision_note: string | null;
    refund_method: string | null;
    can_decide: boolean;
    approve_url: string | null;
    reject_url: string | null;
};

export type RefundListRow = RefundRow & {
    invoice: { id: string; invoice_no: string | null; total_paise: number; show_url: string | null };
    patient: { uhid: string | null; name: string | null };
    payment: { id: string; receipt_no: string | null; amount_paise: number };
};

export type PanelPayment = {
    id: string;
    receipt_no: string | null;
    amount_paise: number;
    method: string;
    received_at: string;
    approved_refunds_paise: number;
    requested_refunds_paise: number;
    refundable_paise: number;
    can_request: boolean;
    request_url: string;
};

export type PanelResponse = {
    invoice: { id: string; invoice_no: string | null; status: string; accepts_refunds: boolean };
    payments: PanelPayment[];
    refunds: Array<RefundRow & { payment: { id: string; receipt_no: string | null } }>;
};

export type ApproveDecision = { refund_method: string; decision_note: string | null };
