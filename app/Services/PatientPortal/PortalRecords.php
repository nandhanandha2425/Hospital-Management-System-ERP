<?php

namespace App\Services\PatientPortal;

use App\Enums\AppointmentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LabResultStatus;
use App\Enums\PrescriptionStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\Patient;
use App\Models\PatientAccount;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use App\Services\Billing\InvoiceTotals;
use App\Services\Opd\TokenService;
use App\Services\Patients\PatientAge;
use App\Services\Scheduling\SlotGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Everything a signed-in patient may read, and nothing else.
 *
 * Ownership: every query starts from the account's ACTIVE links
 * ({@see PatientAccount::ownedPatientIds()}) and reads across the staff branch
 * scope only for those patient IDs. A record of anyone else is "not found" (404).
 *
 * Released documents only:
 * - prescriptions: signed by the doctor and not cancelled;
 * - lab results: approved by the lab (the current approved version);
 * - bills: issued invoices (cancelled ones stay visible, marked), never drafts;
 *   receipts for payments on those invoices.
 * Never: consultation notes, diagnoses, lab order notes, result comments,
 * draft or returned results, unsigned or cancelled prescriptions, draft invoices.
 */
final class PortalRecords
{
    /** @return list<int> */
    public function owned(PatientAccount $account): array
    {
        return $account->ownedPatientIds();
    }

    // ---- Appointments ----------------------------------------------------------------

    /**
     * Upcoming (booked or checked in, from today) and past or cancelled appointments.
     *
     * @return array{upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>}
     */
    public function appointments(PatientAccount $account): array
    {
        $ids = $this->owned($account);
        if ($ids === []) {
            return ['upcoming' => [], 'past' => []];
        }

        $todayUtc = SlotGenerator::localDay(now())->utc();
        $rows = Appointment::acrossBranches()
            ->whereIn('patient_id', $ids)
            ->orderBy('slot_start')
            ->limit(200)
            ->get();

        $present = $this->presenter($rows);
        $upcoming = $rows->filter(fn (Appointment $a) => $this->isUpcoming($a, $todayUtc));
        $past = $rows->reject(fn (Appointment $a) => $this->isUpcoming($a, $todayUtc))->sortByDesc('slot_start');

        return [
            'upcoming' => $upcoming->map($present)->values()->all(),
            'past' => $past->map($present)->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    public function nextAppointment(PatientAccount $account): ?array
    {
        return $this->appointments($account)['upcoming'][0] ?? null;
    }

    /** @return array<string, mixed> */
    public function appointment(PatientAccount $account, int $id): array
    {
        $appointment = Appointment::acrossBranches()->whereIn('patient_id', $this->owned($account))->find($id)
            ?? throw new NotFoundHttpException;

        return ($this->presenter(new Collection([$appointment])))($appointment);
    }

    public static function reference(int $appointmentId): string
    {
        return 'APT-'.str_pad((string) $appointmentId, 6, '0', STR_PAD_LEFT);
    }

    // ---- Prescriptions and lab reports ---------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function prescriptions(PatientAccount $account): array
    {
        $tz = SlotGenerator::timezone();

        return $this->releasedPrescriptions($this->owned($account))
            ->with(['doctor:id,name'])
            ->orderByDesc('signed_at')
            ->limit(100)
            ->get()
            ->map(fn (Prescription $p) => [
                'id' => (string) $p->id,
                'date' => $p->signed_at?->setTimezone($tz)->format('d M Y'),
                'doctor' => (string) ($p->doctor?->name ?? ''),
                'medicines' => PrescriptionItem::acrossBranches()->where('prescription_id', $p->id)->count(),
            ])
            ->values()
            ->all();
    }

    /** The signed prescription with what the print view reads, or 404. */
    public function prescription(PatientAccount $account, int $id): Prescription
    {
        $prescription = $this->releasedPrescriptions($this->owned($account))->find($id) ?? throw new NotFoundHttpException;

        $prescription->setRelation('patient', Patient::acrossBranches()->findOrFail($prescription->patient_id));
        $prescription->setRelation('items', PrescriptionItem::acrossBranches()->where('prescription_id', $prescription->id)->orderBy('position')->orderBy('id')->get());
        $prescription->setRelation('doctor', User::query()->find($prescription->doctor_id, ['id', 'name']));
        $prescription->setRelation('branch', Branch::query()->find($prescription->branch_id));

        return $prescription;
    }

    /** @return list<array<string, mixed>> lab orders that have at least one approved result */
    public function labReports(PatientAccount $account): array
    {
        $tz = SlotGenerator::timezone();
        $ids = $this->owned($account);
        if ($ids === []) {
            return [];
        }

        $orders = LabOrder::acrossBranches()->whereIn('patient_id', $ids)->orderByDesc('created_at')->limit(100)->get(['id', 'patient_id', 'created_at']);
        $items = LabOrderItem::acrossBranches()->whereIn('lab_order_id', $orders->pluck('id'))->get(['id', 'lab_order_id', 'test_name', 'status', 'cancelled_at']);
        $approved = LabResult::acrossBranches()->whereIn('lab_order_item_id', $items->pluck('id'))
            ->where('status', LabResultStatus::Approved->value)->get(['id', 'lab_order_item_id', 'approved_at'])->keyBy('lab_order_item_id');

        $rows = [];
        foreach ($orders as $order) {
            $orderItems = $items->where('lab_order_id', $order->id)->whereNull('cancelled_at');
            $ready = $orderItems->filter(fn (LabOrderItem $i) => $approved->has($i->id));
            if ($ready->isEmpty()) {
                continue;
            }

            $latest = $ready->map(fn (LabOrderItem $i) => $approved[$i->id]->approved_at)->filter()->max();
            $rows[] = [
                'id' => (string) $order->id,
                'date' => $order->created_at?->setTimezone($tz)->format('d M Y'),
                'ready_at' => $latest?->setTimezone($tz)->format('d M Y'),
                'tests' => $ready->pluck('test_name')->values()->all(),
                'pending' => $orderItems->count() - $ready->count(),
            ];
        }

        return $rows;
    }

    /**
     * Data for the printable lab report: approved results only, no comments or order notes.
     *
     * @return array<string, mixed>
     */
    public function labReport(PatientAccount $account, int $orderId): array
    {
        $tz = SlotGenerator::timezone();
        $order = LabOrder::acrossBranches()->whereIn('patient_id', $this->owned($account))->find($orderId) ?? throw new NotFoundHttpException;
        $items = LabOrderItem::acrossBranches()->where('lab_order_id', $order->id)->whereNull('cancelled_at')->orderBy('id')->get();
        $results = LabResult::acrossBranches()->whereIn('lab_order_item_id', $items->pluck('id'))
            ->where('status', LabResultStatus::Approved->value)->get()->keyBy('lab_order_item_id');

        if ($results->isEmpty()) {
            throw new NotFoundHttpException;
        }

        $approvers = User::query()->whereIn('id', $results->pluck('approved_by')->filter()->unique())->pluck('name', 'id');
        $patient = Patient::acrossBranches()->findOrFail($order->patient_id);
        $branch = Branch::query()->find($order->branch_id);

        return [
            'hospital' => (string) config('app.name'),
            'branch' => $branch?->name,
            'branch_code' => $branch?->code,
            'patient' => [
                'name' => $patient->name,
                'uhid' => $patient->uhid,
                'age_sex' => trim(PatientAge::label($patient->dob, $patient->age_years_approx).' · '.ucfirst($patient->gender->value), ' ·'),
            ],
            'ordered_on' => $order->created_at?->setTimezone($tz)->format('d M Y'),
            'rows' => $items->filter(fn (LabOrderItem $i) => $results->has($i->id))->map(function (LabOrderItem $i) use ($results, $approvers, $tz) {
                /** @var LabResult $r */
                $r = $results[$i->id];

                return [
                    'test' => $i->test_name,
                    'accession' => $i->accession_no,
                    'value' => $r->value,
                    'unit' => $r->unit,
                    'ref_range' => $r->ref_range,
                    'flag' => $r->flag?->value,
                    'approved_by' => (string) ($approvers[$r->approved_by] ?? ''),
                    'approved_at' => $r->approved_at?->setTimezone($tz)->format('d M Y, g:i A'),
                ];
            })->values()->all(),
            'pending' => $items->count() - $results->count(),
        ];
    }

    // ---- Bills and receipts -----------------------------------------------------------

    /**
     * Issued and cancelled invoices with totals and their receipts; plus the outstanding balance.
     *
     * @return array{invoices: list<array<string, mixed>>, outstanding_paise: int}
     */
    public function bills(PatientAccount $account): array
    {
        $tz = SlotGenerator::timezone();
        $invoices = $this->releasedInvoices($this->owned($account))->orderByDesc('issued_at')->limit(100)->get();
        $totals = InvoiceTotals::forInvoices($invoices);
        $payments = Payment::acrossBranches()->whereIn('invoice_id', $invoices->pluck('id'))->orderBy('received_at')->get()->groupBy('invoice_id');

        $outstanding = 0;
        $rows = $invoices->map(function (Invoice $invoice) use ($totals, $payments, $tz, &$outstanding) {
            $t = $totals[$invoice->id];
            $cancelled = $invoice->status === InvoiceStatus::Cancelled;
            $balance = $cancelled ? 0 : max(0, $t->balance());
            $outstanding += $balance;

            return [
                'id' => (string) $invoice->id,
                'invoice_no' => $invoice->invoice_no,
                'date' => $invoice->issued_at?->setTimezone($tz)->format('d M Y'),
                'status' => $invoice->status->value,
                'total_paise' => $t->total,
                'paid_paise' => $t->netPaid(),
                'balance_paise' => $balance,
                'receipts' => ($payments[$invoice->id] ?? collect())->map(fn (Payment $p) => [
                    'id' => (string) $p->id,
                    'receipt_no' => $p->receipt_no,
                    'date' => $p->received_at?->setTimezone($tz)->format('d M Y'),
                    'amount_paise' => (int) $p->amount_paise,
                ])->values()->all(),
            ];
        })->values()->all();

        return ['invoices' => $rows, 'outstanding_paise' => $outstanding];
    }

    /**
     * The data `billing.invoice` prints, for an owned, issued (or cancelled) invoice.
     *
     * @return array<string, mixed>
     */
    public function invoicePrint(PatientAccount $account, int $id): array
    {
        $invoice = $this->releasedInvoices($this->owned($account))->find($id) ?? throw new NotFoundHttpException;
        $patient = Patient::acrossBranches()->findOrFail($invoice->patient_id);
        $encounter = $invoice->encounter_id ? Encounter::acrossBranches()->find($invoice->encounter_id) : null;
        $doctor = $encounter ? User::query()->find($encounter->doctor_id, ['id', 'name']) : null;
        $branch = Branch::query()->find($invoice->branch_id);

        return [
            'hospital' => (string) config('app.name'),
            'branch' => $branch?->name,
            'branch_code' => $branch?->code,
            'invoice' => [
                'invoice_no' => $invoice->invoice_no,
                'status' => $invoice->status->value,
                'issued_at' => $invoice->issued_at?->toIso8601String(),
                'discount_reason' => $invoice->discount_reason,
                ...InvoiceTotals::for($invoice)->toArray(),
            ],
            'patient' => ['name' => $patient->name, 'uhid' => $patient->uhid],
            'encounter' => $encounter ? [
                'token' => TokenService::label((int) $encounter->token_no),
                'date' => $encounter->token_date?->toDateString(),
                'doctor' => $doctor?->name,
            ] : null,
            'items' => InvoiceItem::acrossBranches()->where('invoice_id', $invoice->id)->orderBy('id')->get()
                ->map(fn (InvoiceItem $item) => [
                    'description' => $item->description,
                    'quantity' => (int) $item->quantity,
                    'unit_price_paise' => (int) $item->unit_price_paise,
                    'amount_paise' => (int) $item->amount_paise,
                ])->values()->all(),
            'payments' => Payment::acrossBranches()->where('invoice_id', $invoice->id)->orderBy('received_at')->get()
                ->map(fn (Payment $p) => [
                    'receipt_no' => $p->receipt_no,
                    'amount_paise' => (int) $p->amount_paise,
                    'method' => $p->method->value,
                    'received_at' => $p->received_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }

    /**
     * The data `billing.receipt` prints, for a payment on an owned, issued invoice.
     *
     * @return array<string, mixed>
     */
    public function receiptPrint(PatientAccount $account, int $paymentId): array
    {
        $payment = Payment::acrossBranches()
            ->whereIn('invoice_id', $this->releasedInvoices($this->owned($account))->select('id'))
            ->find($paymentId) ?? throw new NotFoundHttpException;
        $invoice = Invoice::acrossBranches()->findOrFail($payment->invoice_id);
        $payment->setRelation('invoice', $invoice);
        $payment->setRelation('receiver', User::query()->find($payment->received_by, ['id', 'name']));
        $branch = Branch::query()->find($payment->branch_id);

        return [
            'hospital' => (string) config('app.name'),
            'branch' => $branch?->name,
            'branch_code' => $branch?->code,
            'payment' => $payment,
            'invoice' => $invoice,
            'patient' => Patient::acrossBranches()->findOrFail($invoice->patient_id),
            'totals' => InvoiceTotals::for($invoice),
        ];
    }

    // ---- Internals -------------------------------------------------------------------

    /**
     * @param  list<int>  $patientIds
     * @return Builder<Prescription>
     */
    private function releasedPrescriptions(array $patientIds): Builder
    {
        return Prescription::acrossBranches()
            ->whereIn('patient_id', $patientIds)
            ->where('status', PrescriptionStatus::Active->value)
            ->whereNotNull('signed_at');
    }

    /**
     * @param  list<int>  $patientIds
     * @return Builder<Invoice>
     */
    private function releasedInvoices(array $patientIds): Builder
    {
        return Invoice::acrossBranches()
            ->whereIn('patient_id', $patientIds)
            ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::Cancelled->value])
            ->whereNotNull('issued_at');
    }

    private function isUpcoming(Appointment $a, CarbonImmutable $todayUtc): bool
    {
        return in_array($a->status, [AppointmentStatus::Booked, AppointmentStatus::CheckedIn], true) && $a->slot_start >= $todayUtc;
    }

    /**
     * A presenter for a batch of appointments (doctors, specialties, branches and tokens loaded once).
     *
     * @param  Collection<int, Appointment>  $rows
     * @return \Closure(Appointment): array<string, mixed>
     */
    private function presenter(Collection $rows): \Closure
    {
        $tz = SlotGenerator::timezone();
        $doctors = User::query()->with('department:id,name')->whereIn('id', $rows->pluck('doctor_id')->unique())->get(['id', 'name', 'department_id'])->keyBy('id');
        $branches = Branch::query()->whereIn('id', $rows->pluck('branch_id')->unique())->get(['id', 'name'])->keyBy('id');
        $tokens = Encounter::acrossBranches()->whereIn('appointment_id', $rows->pluck('id'))->get(['id', 'appointment_id', 'token_no'])->keyBy('appointment_id');

        return function (Appointment $a) use ($tz, $doctors, $branches, $tokens): array {
            $doctor = $doctors->get($a->doctor_id);
            $start = $a->slot_start->setTimezone($tz);
            $token = $tokens->get($a->id);

            return [
                'id' => (string) $a->id,
                'reference' => self::reference((int) $a->id),
                'doctor' => (string) ($doctor?->name ?? ''),
                'specialty' => (string) ($doctor?->department?->name ?? 'General OPD'),
                'branch' => (string) ($branches->get($a->branch_id)?->name ?? ''),
                'start' => $start->toIso8601String(),
                'date_label' => $start->format('l, j F Y'),
                'time_label' => $start->format('g:i A'),
                'status' => $a->status->value,
                'status_label' => match ($a->status) {
                    AppointmentStatus::Booked => 'Booked',
                    AppointmentStatus::CheckedIn => 'Checked in',
                    AppointmentStatus::Completed => 'Completed',
                    AppointmentStatus::Cancelled => 'Cancelled',
                    AppointmentStatus::NoShow => 'Missed',
                },
                'visit_type' => $a->visit_type->value === 'follow_up' ? 'Follow-up visit' : 'New visit',
                'booked_online' => $a->bookedOnline(),
                'token' => $token !== null && $token->token_no !== null ? TokenService::label((int) $token->token_no) : null,
            ];
        };
    }
}
