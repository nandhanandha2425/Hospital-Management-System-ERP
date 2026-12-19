<?php

namespace App\Http\Controllers\PatientPortal;

use App\Http\Controllers\Controller;
use App\Models\PatientAccount;
use App\Services\Audit\AuditLogger;
use App\Services\PatientPortal\PortalRecords;
use App\Services\PatientPortal\PortalSession;
use Illuminate\Contracts\View\View;

/**
 * Printable copies of the patient's released documents (open in a new tab,
 * print or save as PDF). Ownership and release are enforced by PortalRecords:
 * anything else is a 404. Each opening is audited.
 */
class DocumentController extends Controller
{
    public function __construct(
        private readonly PortalRecords $records,
        private readonly AuditLogger $audit,
    ) {}

    public function prescription(int $prescription): View
    {
        $account = $this->account();
        $model = $this->records->prescription($account, $prescription);
        $this->opened($account, 'prescription', $prescription, (int) $model->branch_id);

        return view('prescriptions.print', ['prescription' => $model]);
    }

    public function labReport(int $order): View
    {
        $account = $this->account();
        $data = $this->records->labReport($account, $order);
        $this->opened($account, 'lab_order', $order, null);

        return view('patient.lab-report', $data);
    }

    public function invoice(int $invoice): View
    {
        $account = $this->account();
        $data = $this->records->invoicePrint($account, $invoice);
        $this->opened($account, 'invoice', $invoice, null);

        return view('billing.invoice', $data);
    }

    public function receipt(int $payment): View
    {
        $account = $this->account();
        $data = $this->records->receiptPrint($account, $payment);
        $this->opened($account, 'payment', $payment, (int) $data['payment']->branch_id);

        return view('billing.receipt', $data);
    }

    private function opened(PatientAccount $account, string $type, int $id, ?int $branchId): void
    {
        $this->audit->recordForPatient('patient_portal.document_opened', [$type, $id], (int) $account->id, $branchId);
    }

    private function account(): PatientAccount
    {
        return PortalSession::account() ?? abort(401);
    }
}
