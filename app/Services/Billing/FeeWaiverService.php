<?php

namespace App\Services\Billing;

use App\Enums\FeeStatus;
use App\Enums\InvoiceStatus;
use App\Models\Encounter;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Waives an encounter's consultation fee (billing.invoices.edit, reason required, audited `billing.fee.waived`). */
class FeeWaiverService
{
    public function waive(User $actor, Encounter $encounter, string $reason): void
    {
        Gate::forUser($actor)->authorize('billing.invoices.edit');
        abort_unless($actor->belongsToBranch((int) $encounter->branch_id), 404);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a reason for waiving the fee.']);
        }
        DB::transaction(function () use ($encounter, $reason) {
            $locked = Encounter::query()->lockForUpdate()->findOrFail($encounter->id);
            if ($locked->fee_status !== FeeStatus::Pending) {
                throw ValidationException::withMessages(['encounter' => "The fee is already {$locked->fee_status->value}."]);
            }
            $onInvoice = InvoiceItem::query()->where('source_type', InvoiceBuilder::SOURCE_ENCOUNTER)->where('source_id', $locked->id)
                ->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Cancelled->value))->exists();
            if ($onInvoice) {
                throw ValidationException::withMessages(['encounter' => 'The consultation fee is on an invoice. Remove the line or cancel the invoice first.']);
            }
            $locked->update(['fee_status' => FeeStatus::Waived]);
            audit('billing.fee.waived', $locked, $reason, ['encounter_id' => $locked->id, 'patient_id' => $locked->patient_id]);
        }, 3);
    }
}
