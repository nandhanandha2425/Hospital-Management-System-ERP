<?php

namespace App\Services\Billing;

use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\LabItemStatus;
use App\Models\Encounter;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LabOrderItem;
use App\Models\Payment;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Invoice lifecycle: draft (editable) -> issued (frozen, numbered) -> cancelled.
 * Every write locks the invoice row; adding source lines also locks the encounter
 * row so a source can never land on two non-cancelled invoices. When both are
 * locked the order is always encounter first, then invoice (no lock-order deadlocks).
 * Audit metadata holds ids, counts and paise only (no names, no line text).
 */
class InvoiceService
{
    public function __construct(
        private readonly InvoiceBuilder $builder,
        private readonly NumberSequence $numbers,
    ) {}

    /**
     * Opens a draft for the encounter with the chosen proposed lines (all proposals when $sourceKeys is null).
     * If the encounter already has a draft, the lines are added to that draft instead.
     *
     * @param  list<string>|null  $sourceKeys  e.g. ["encounter:5", "lab_order_item:9"]
     */
    public function createForEncounter(User $actor, Encounter $encounter, ?array $sourceKeys = null): Invoice
    {
        Gate::forUser($actor)->authorize('create', [Invoice::class, $encounter]);

        return DB::transaction(function () use ($actor, $encounter, $sourceKeys) {
            $lockedEncounter = Encounter::query()->lockForUpdate()->findOrFail($encounter->id);
            $invoice = Invoice::query()->where('encounter_id', $lockedEncounter->id)->where('status', InvoiceStatus::Draft->value)
                ->orderBy('id')->lockForUpdate()->first();
            if ($invoice === null) {
                $invoice = Invoice::create([
                    'branch_id' => $lockedEncounter->branch_id,
                    'patient_id' => $lockedEncounter->patient_id,
                    'encounter_id' => $lockedEncounter->id,
                    'status' => InvoiceStatus::Draft,
                    'created_by' => $actor->id,
                ]);
                audit('billing.invoice.created', $invoice, null, ['encounter_id' => $lockedEncounter->id]);
            }
            $keys = $sourceKeys ?? array_column($this->builder->proposals($lockedEncounter), 'key');
            if ($keys !== []) {
                $this->insertSources($invoice, $lockedEncounter, $keys);
            }

            return $invoice->refresh();
        }, 3);
    }

    /** @param  list<string>  $sourceKeys */
    public function addSources(User $actor, Invoice $invoice, array $sourceKeys): void
    {
        Gate::forUser($actor)->authorize('update', $invoice);
        if ($invoice->encounter_id === null) {
            throw ValidationException::withMessages(['sources' => 'This invoice is not linked to a visit.']);
        }
        DB::transaction(function () use ($invoice, $sourceKeys) {
            // Lock order is always encounter, then invoice (as in createForEncounter and PaymentService).
            $encounter = Encounter::query()->lockForUpdate()->findOrFail($invoice->encounter_id);
            $this->insertSources($this->lockDraft($invoice), $encounter, $sourceKeys);
        }, 3);
    }

    public function addOtherLine(User $actor, Invoice $invoice, string $description, int $quantity, int $unitPricePaise): void
    {
        if (trim($description) === '' || $quantity < 1 || $quantity > 999 || $unitPricePaise < 0 || $unitPricePaise > Money::MAX_PAISE) {
            throw ValidationException::withMessages(['description' => 'Enter a description, a quantity from 1 to 999 and a valid price.']);
        }
        $this->editDraft($actor, $invoice, function (Invoice $locked) use ($description, $quantity, $unitPricePaise) {
            $item = $locked->items()->create([
                'branch_id' => $locked->branch_id,
                'kind' => InvoiceItemKind::Other,
                'description' => mb_substr(trim($description), 0, 200),
                'quantity' => $quantity,
                'unit_price_paise' => $unitPricePaise,
                'amount_paise' => $quantity * $unitPricePaise,
            ]);
            $this->recalculate($locked);
            audit('billing.invoice.line.added', $locked, null, ['item_id' => $item->id, 'kind' => 'other', 'amount_paise' => $item->amount_paise]);
        });
    }

    public function removeLine(User $actor, Invoice $invoice, InvoiceItem $item): void
    {
        abort_unless((int) $item->invoice_id === (int) $invoice->id, 404);
        $this->editDraft($actor, $invoice, function (Invoice $locked) use ($item) {
            $amount = (int) $item->amount_paise;
            $subtotal = (int) $locked->items()->sum('amount_paise') - $amount;
            if ($locked->discount_paise > $subtotal) {
                throw ValidationException::withMessages(['item' => 'Reduce the discount first: it would exceed the remaining subtotal.']);
            }
            $meta = ['item_id' => $item->id, 'kind' => $item->kind->value, 'source_type' => $item->source_type, 'source_id' => $item->source_id, 'amount_paise' => $amount];
            InvoiceItem::query()->whereKey($item->id)->delete();
            $this->recalculate($locked);
            audit('billing.invoice.line.removed', $locked, null, $meta);
        });
    }

    public function setDiscount(User $actor, Invoice $invoice, int $discountPaise, ?string $reason): void
    {
        $reason = $reason !== null ? trim($reason) : null;
        if ($discountPaise < 0) {
            throw ValidationException::withMessages(['discount' => 'The discount cannot be negative.']);
        }
        if ($discountPaise > 0 && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages(['discount_reason' => 'Enter a reason for the discount.']);
        }
        $this->editDraft($actor, $invoice, function (Invoice $locked) use ($discountPaise, $reason) {
            $subtotal = (int) $locked->items()->sum('amount_paise');
            if ($discountPaise > $subtotal) {
                throw ValidationException::withMessages(['discount' => 'The discount cannot be more than the subtotal.']);
            }
            $previous = (int) $locked->discount_paise;
            $locked->discount_paise = $discountPaise;
            $locked->discount_reason = $discountPaise > 0 ? $reason : null;
            $this->recalculate($locked);
            audit('billing.invoice.discount.set', $locked, $discountPaise > 0 ? $reason : null, [
                'previous_discount_paise' => $previous,
                'discount_paise' => $discountPaise,
                'subtotal_paise' => $subtotal,
            ]);
        });
    }

    /** Freezes the lines and assigns the invoice number. */
    public function issue(User $actor, Invoice $invoice): Invoice
    {
        $this->editDraft($actor, $invoice, function (Invoice $locked) use ($actor) {
            $this->recalculate($locked);
            $count = $locked->items()->count();
            if ($count === 0) {
                throw ValidationException::withMessages(['invoice' => 'Add at least one line before issuing.']);
            }
            if ($locked->total_paise <= 0) {
                throw ValidationException::withMessages(['invoice' => 'The total is zero. Use the fee waiver instead of a full discount.']);
            }
            // A lab test cancelled after it was put on this draft must not be billed.
            $labIds = $locked->items()->where('source_type', InvoiceBuilder::SOURCE_LAB)->pluck('source_id');
            if ($labIds->isNotEmpty() && LabOrderItem::query()->whereIn('id', $labIds)->where('status', LabItemStatus::Cancelled->value)->exists()) {
                throw ValidationException::withMessages(['invoice' => 'A lab test on this invoice was cancelled. Remove its line before issuing.']);
            }
            $locked->forceFill([
                'invoice_no' => $this->numbers->next((int) $locked->branch_id, NumberSequence::INVOICE),
                'status' => InvoiceStatus::Issued,
                'issued_at' => now(),
                'issued_by' => $actor->id,
            ])->save();
            audit('billing.invoice.issued', $locked, null, [
                'invoice_no' => $locked->invoice_no,
                'item_count' => $count,
                'total_paise' => (int) $locked->total_paise,
            ]);
        });

        return $invoice->refresh();
    }

    /** A draft, or an issued invoice without payments, can be cancelled with a reason. */
    public function cancel(User $actor, Invoice $invoice, string $reason): void
    {
        Gate::forUser($actor)->authorize('update', $invoice);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a cancellation reason.']);
        }
        DB::transaction(function () use ($actor, $invoice, $reason) {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status === InvoiceStatus::Cancelled) {
                throw ValidationException::withMessages(['invoice' => 'This invoice is already cancelled.']);
            }
            if (Payment::query()->where('invoice_id', $locked->id)->exists()) {
                throw ValidationException::withMessages(['invoice' => 'This invoice has payments. Request a refund instead of cancelling.']);
            }
            $from = $locked->status->value;
            $locked->forceFill([
                'status' => InvoiceStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancel_reason' => trim($reason),
            ])->save();
            audit('billing.invoice.cancelled', $locked, trim($reason), ['from_status' => $from, 'invoice_no' => $locked->invoice_no]);
        }, 3);
    }

    /** Runs $change on the locked invoice, which must still be a draft. */
    private function editDraft(User $actor, Invoice $invoice, Closure $change): void
    {
        Gate::forUser($actor)->authorize('update', $invoice);
        DB::transaction(fn () => $change($this->lockDraft($invoice)), 3);
    }

    /** Locks the invoice row (inside the caller's transaction) and requires it to still be a draft. */
    private function lockDraft(Invoice $invoice): Invoice
    {
        $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
        if ($locked->status !== InvoiceStatus::Draft) {
            throw ValidationException::withMessages(['invoice' => 'Only a draft invoice can be changed.']);
        }

        return $locked;
    }

    /** @param  list<string>  $keys */
    private function insertSources(Invoice $invoice, Encounter $lockedEncounter, array $keys): void
    {
        $keys = array_values(array_unique($keys));
        $candidates = collect($this->builder->candidates($lockedEncounter))->keyBy('key');
        $billed = $this->builder->billedSources($lockedEncounter);
        foreach ($keys as $key) {
            [$type] = explode(':', (string) $key, 2) + [1 => null];
            $line = $candidates->get($key);
            if ($line === null) {
                $message = in_array($type, [InvoiceBuilder::SOURCE_ENCOUNTER, InvoiceBuilder::SOURCE_LAB, InvoiceBuilder::SOURCE_DISPENSING], true)
                    ? 'One of the selected lines is already billed or does not belong to this visit.'
                    : 'Unknown line type.';
                throw ValidationException::withMessages(['sources' => $message]);
            }
            if (! $line['available']) {
                throw ValidationException::withMessages(['sources' => $line['blocked']]);
            }
            if (isset($billed[$line['source_type']][$line['source_id']])) {
                throw ValidationException::withMessages(['sources' => 'One of the selected lines is already billed.']);
            }
        }
        $amount = 0;
        foreach ($keys as $key) {
            $line = $candidates->get($key);
            $invoice->items()->create([
                'branch_id' => $invoice->branch_id,
                'kind' => $line['kind'],
                'description' => $line['description'],
                'source_type' => $line['source_type'],
                'source_id' => $line['source_id'],
                'quantity' => $line['quantity'],
                'unit_price_paise' => $line['unit_price_paise'],
                'amount_paise' => $line['amount_paise'],
            ]);
            $amount += $line['amount_paise'];
        }
        $this->recalculate($invoice);
        audit('billing.invoice.line.added', $invoice, null, [
            'encounter_id' => $lockedEncounter->id,
            'item_count' => count($keys),
            'amount_paise' => $amount,
            'sources' => $keys,
        ]);
    }

    private function recalculate(Invoice $invoice): void
    {
        $subtotal = (int) InvoiceItem::query()->where('invoice_id', $invoice->id)->sum('amount_paise');
        $invoice->forceFill([
            'subtotal_paise' => $subtotal,
            'total_paise' => max(0, $subtotal - (int) $invoice->discount_paise),
        ])->save();
    }
}
