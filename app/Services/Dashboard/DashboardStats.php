<?php

namespace App\Services\Dashboard;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\FeeStatus;
use App\Enums\InvoiceStatus;
use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Enums\PatientLinkStatus;
use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\Patient;
use App\Models\PatientAccountLink;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Opd\OpdClock;
use App\Services\Opd\QueueService;
use App\Services\Pharmacy\StockReport;
use App\Services\Vitals\VitalsQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Counts for the role dashboards. Counts only: no names or other patient details
 * except the single "next patient" shown to the doctor whose queue it is.
 * Branch scoping comes from the models' global scope, so every number is limited
 * to the signed-in user's branches.
 */
class DashboardStats
{
    public function __construct(
        private readonly OpdClock $clock,
        private readonly QueueService $queue,
        private readonly VitalsQueue $vitals,
    ) {}

    /** @return array<string, mixed> */
    public function reception(): array
    {
        [$from, $to] = $this->clock->dayBoundsUtc($this->clock->today());
        $byStatus = Appointment::query()
            ->whereBetween('slot_start', [$from, $to])
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $today = $this->todayEncounters();

        return [
            'date' => $this->clock->today(),
            'appointments' => [
                'booked' => (int) ($byStatus[AppointmentStatus::Booked->value] ?? 0),
                'checked_in' => (int) ($byStatus[AppointmentStatus::CheckedIn->value] ?? 0),
                'no_show' => (int) ($byStatus[AppointmentStatus::NoShow->value] ?? 0),
                'cancelled' => (int) ($byStatus[AppointmentStatus::Cancelled->value] ?? 0),
            ],
            'walk_ins' => (clone $today)->where('source', EncounterSource::WalkIn->value)->count(),
            'waiting' => (clone $today)->where('status', EncounterStatus::Waiting->value)->count(),
            'in_consult' => (clone $today)->where('status', EncounterStatus::InConsult->value)->count(),
            'completed' => (clone $today)->where('status', EncounterStatus::Completed->value)->count(),
            'registered_today' => Patient::query()->whereBetween('created_at', [$from, $to])->count(),
            'online_today' => Appointment::query()->whereBetween('slot_start', [$from, $to])
                ->where('source', AppointmentSource::PatientPortal->value)->count(),
            'signups_to_confirm' => PatientAccountLink::query()->where('status', PatientLinkStatus::Pending->value)->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function doctor(User $doctor): array
    {
        $line = $this->queue->forDoctor($doctor);
        $next = $line->first(fn (Encounter $e) => $e->status === EncounterStatus::Waiting);

        return [
            'date' => $this->clock->today(),
            'waiting' => $line->where('status', EncounterStatus::Waiting)->count(),
            'in_consult' => $line->where('status', EncounterStatus::InConsult)->count(),
            'completed' => $this->todayEncounters()
                ->where('doctor_id', $doctor->getKey())
                ->where('status', EncounterStatus::Completed->value)
                ->count(),
            'next' => $next ? [
                'token' => 'T-'.str_pad((string) $next->token_no, 2, '0', STR_PAD_LEFT),
                'patient' => $next->patient?->name,
                'waiting_minutes' => max(0, (int) $next->checked_in_at?->diffInMinutes($this->clock->now())),
            ] : null,
            'results_ready' => $this->doctorResultsReady($doctor),
            'results_to_release' => $this->doctorResultsToRelease($doctor),
        ];
    }

    /* ---- Lab results workstream (docs/lab-results.md) ---- */

    /** Approved lab items on this doctor's orders that the doctor has not opened yet (an approved correction counts again). */
    public function doctorResultsReady(User $doctor): int
    {
        return LabOrderItem::query()
            ->where('status', LabItemStatus::Approved->value)
            ->whereNull('doctor_viewed_at')
            ->whereHas('order', fn (Builder $q) => $q->where('ordered_by', $doctor->getKey()))
            ->count();
    }

    /** Approved results of this doctor's patients (as in the results inbox) not yet released to the patient portal. */
    public function doctorResultsToRelease(User $doctor): int
    {
        return LabResult::query()
            ->where('status', LabResultStatus::Approved->value)
            ->whereNull('released_at')
            ->whereHas('item.order', fn (Builder $order) => $order->where(fn (Builder $q) => $q
                ->where('ordered_by', $doctor->getKey())
                ->orWhereHas('encounter', fn (Builder $e) => $e->where('doctor_id', $doctor->getKey()))))
            ->count();
    }

    /* ---- end lab results ---- */

    /** @return array<string, mixed> */
    public function nurse(User $nurse): array
    {
        $today = $this->todayEncounters();

        return [
            'date' => $this->clock->today(),
            'waiting_for_vitals' => count($this->vitals->entriesFor($nurse)),
            'in_consult' => (clone $today)->where('status', EncounterStatus::InConsult->value)->count(),
            'checked_in_today' => (clone $today)->count(),
            'samples_to_collect' => LabOrderItem::query()->where('status', 'ordered')->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function admin(User $admin): array
    {
        $branchIds = $admin->branchIds();
        $staff = fn (): Builder => User::query()->whereHas('branches', fn (Builder $q) => $q->whereIn('branches.id', $branchIds));
        $active = $staff()->where('is_active', true)->get(['id', 'must_change_password', 'two_factor_secret', 'two_factor_confirmed_at'])->load('roles:id,name');

        [$from, $to] = $this->clock->dayBoundsUtc($this->clock->today());

        return [
            'date' => $this->clock->today(),
            'active_staff' => $active->count(),
            'deactivated_staff' => $staff()->where('is_active', false)->count(),
            // Accounts created but never signed in with a self-chosen password.
            'awaiting_first_login' => $active->where('must_change_password', true)->count(),
            // Doctor, billing and admin accounts that have not finished two-factor setup.
            'two_factor_pending' => $active->filter(fn (User $u) => $u->requiresTwoFactor() && ! $u->hasTwoFactorEnabled())->count(),
            'audit_events_today' => AuditLog::query()->whereBetween('occurred_at', [$from, $to])->count(),
            'refunds_awaiting_approval' => $this->adminRefunds($admin),
        ];
    }

    /* ---- Refunds workstream (docs/refunds.md) ---- */

    /** Requested refunds in the user's branches that this user may decide (their own requests excluded). */
    public function adminRefunds(User $user): int
    {
        if (! $user->hasPermission('billing.refunds.approve')) {
            return 0;
        }

        return Refund::query()
            ->where('status', RefundStatus::Requested->value)
            ->where('requested_by', '!=', $user->getKey())
            ->count();
    }

    /* ---- end refunds ---- */

    public function lab(): array
    {
        $open = LabOrderItem::query()->whereIn('status', ['ordered', 'collected', 'received', 'entered']);
        $counts = (clone $open)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'awaiting_collection' => (int) ($counts['ordered'] ?? 0),
            'awaiting_receipt' => (int) ($counts['collected'] ?? 0),
            'awaiting_entry' => (int) ($counts['received'] ?? 0),
            'awaiting_approval' => (int) ($counts['entered'] ?? 0),
            'urgent' => $open->whereHas('order', fn ($q) => $q->where('priority', 'urgent'))->count(),
        ];
    }

    /* ---- Pharmacy stock workstream (docs/pharmacy-stock.md) ---- */

    /** @return array<string, int> */
    public function pharmacy(): array
    {
        $report = app(StockReport::class);

        return [
            'low_stock' => $report->lowStockCount(),
            'expiring_30' => $report->expiringBatches(30)->count(),
            'expired_with_stock' => $report->expiredBatches()->count(),
            'awaiting_dispense' => $report->prescriptionsWaiting(),
        ];
    }

    /* ---- end pharmacy stock ---- */

    /* ---- Billing core workstream (docs/billing.md) ---- */

    /**
     * Today's collections by method (payments received today, hospital-local day), issued invoices
     * with a balance, drafts, and signed consultations whose fee is still pending. Counts and paise only.
     *
     * @return array<string, mixed>
     */
    public function billing(): array
    {
        [$from, $to] = $this->clock->dayBoundsUtc($this->clock->today());
        $byMethod = Payment::query()->where('received_at', '>=', $from)->where('received_at', '<', $to)
            ->toBase()->selectRaw('method, count(*) as payments, sum(amount_paise) as total')->groupBy('method')->get()->keyBy('method');
        $collections = [];
        foreach (PaymentMethod::cases() as $method) {
            $row = $byMethod[$method->value] ?? null;
            $collections[$method->value] = ['count' => (int) ($row->payments ?? 0), 'total_paise' => (int) ($row->total ?? 0)];
        }

        $paid = DB::table('payments')->selectRaw('coalesce(sum(amount_paise), 0)')->whereColumn('payments.invoice_id', 'invoices.id');
        $refunded = DB::table('refunds')->selectRaw('coalesce(sum(amount_paise), 0)')->whereColumn('refunds.invoice_id', 'invoices.id')
            ->where('refunds.status', RefundStatus::Approved->value);

        return [
            'date' => $this->clock->today(),
            'collections' => $collections,
            'collected_today_paise' => array_sum(array_column($collections, 'total_paise')),
            // balance = total - (paid - approved refunds) > 0, the same derivation as InvoiceTotals.
            'awaiting_payment' => Invoice::query()->where('status', InvoiceStatus::Issued->value)
                ->whereRaw('invoices.total_paise + ('.$refunded->toSql().') > ('.$paid->toSql().')', [...$refunded->getBindings(), ...$paid->getBindings()])
                ->count(),
            'drafts' => Invoice::query()->where('status', InvoiceStatus::Draft->value)->count(),
            'fees_pending' => Encounter::query()->where('fee_status', FeeStatus::Pending->value)
                ->whereHas('consultation', fn (Builder $q) => $q->where('status', ConsultationStatus::Signed->value))
                ->count(),
        ];
    }

    /* ---- end billing core ---- */

    /** @return Builder<Encounter> */
    private function todayEncounters(): Builder
    {
        return Encounter::query()->where('token_date', $this->clock->storedDate($this->clock->today()));
    }
}
