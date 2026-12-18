<?php

namespace App\Services\Pharmacy;

use App\Enums\StockMovementType;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Opd\OpdClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The ONLY code that changes `medicine_batches.quantity_on_hand`. Every change
 * writes an append-only `stock_movements` row in the same transaction, under a
 * row lock on the batch, so stock can never go negative or drift from the ledger.
 *
 * Expired batches are never dispensed (hospital-local date). Dispensing takes
 * the earliest-expiring batch first (FEFO). Never rely on affected-row counts.
 */
class StockService
{
    public function __construct(private readonly OpdClock $clock) {}

    /**
     * Receive a new batch (`pharmacy.stock.manage`).
     *
     * @param  array{batch_no: string, expiry_date: string, unit_price_paise: int, quantity: int, supplier_name?: ?string}  $data
     */
    public function receive(User $actor, Medicine $medicine, array $data): MedicineBatch
    {
        Gate::forUser($actor)->authorize('pharmacy.stock.manage');

        if ((int) $data['quantity'] < 1) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be at least 1.']);
        }
        if ($data['expiry_date'] <= $this->clock->today()) {
            throw ValidationException::withMessages(['expiry_date' => 'This batch is already expired or expires today.']);
        }

        return DB::transaction(function () use ($actor, $medicine, $data) {
            if (MedicineBatch::query()->where('medicine_id', $medicine->id)->where('batch_no', $data['batch_no'])->exists()) {
                throw ValidationException::withMessages(['batch_no' => 'This batch number already exists for the medicine.']);
            }

            $batch = MedicineBatch::create([
                'branch_id' => $medicine->branch_id,
                'medicine_id' => $medicine->id,
                'batch_no' => $data['batch_no'],
                'expiry_date' => $data['expiry_date'],
                'unit_price_paise' => $data['unit_price_paise'],
                'received_quantity' => $data['quantity'],
                'quantity_on_hand' => $data['quantity'],
                'supplier_name' => $data['supplier_name'] ?? null,
                'received_at' => now(),
                'received_by' => $actor->id,
                'is_active' => true,
            ]);

            $this->ledger($batch, StockMovementType::Receipt, (int) $data['quantity'], null, $actor, null, null);
            audit('pharmacy.stock.received', $batch, null, ['medicine_id' => $medicine->id, 'quantity' => (int) $data['quantity']]);

            return $batch;
        });
    }

    /**
     * Take stock for a dispensing, earliest expiry first, never from expired or
     * inactive batches. Returns the allocation as [[batch, quantity], ...].
     * Caller must be inside the dispensing transaction. No permission check
     * here: the dispensing service authorizes `prescriptions.dispense`.
     *
     * @return list<array{batch: MedicineBatch, quantity: int}>
     */
    public function consume(User $actor, Medicine $medicine, int $quantity, string $referenceType, int $referenceId): array
    {
        if ($quantity < 1) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be at least 1.']);
        }

        // Compare with the value Eloquent stores for a date (SQLite keeps 'Y-m-d 00:00:00'), so a batch expiring today is excluded everywhere.
        $today = $this->clock->storedDate($this->clock->today());
        $batches = MedicineBatch::query()
            ->where('medicine_id', $medicine->id)
            ->where('is_active', true)
            ->where('expiry_date', '>', $today)
            ->where('quantity_on_hand', '>', 0)
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ((int) $batches->sum('quantity_on_hand') < $quantity) {
            throw ValidationException::withMessages([
                'quantity' => "Not enough unexpired stock for {$medicine->name}. Available: {$batches->sum('quantity_on_hand')}.",
            ]);
        }

        $remaining = $quantity;
        $allocation = [];
        foreach ($batches as $batch) {
            if ($remaining === 0) {
                break;
            }
            $take = min($remaining, (int) $batch->quantity_on_hand);
            $batch->quantity_on_hand -= $take;
            $batch->save();
            $this->ledger($batch, StockMovementType::Dispense, -$take, null, $actor, $referenceType, $referenceId);
            $allocation[] = ['batch' => $batch, 'quantity' => $take];
            $remaining -= $take;
        }

        return $allocation;
    }

    /**
     * Correct stock up or down (`pharmacy.stock.adjust`, head pharmacist). Reason required.
     */
    public function adjust(User $actor, MedicineBatch $batch, int $delta, string $reason): MedicineBatch
    {
        Gate::forUser($actor)->authorize('pharmacy.stock.adjust');

        return $this->change($actor, $batch, $delta, $reason, StockMovementType::Adjustment, 'pharmacy.stock.adjusted');
    }

    /** Write off the whole remaining quantity of a batch (expired, damaged). Reason required. */
    public function writeOff(User $actor, MedicineBatch $batch, string $reason): MedicineBatch
    {
        Gate::forUser($actor)->authorize('pharmacy.stock.adjust');

        return DB::transaction(function () use ($actor, $batch, $reason) {
            $locked = MedicineBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $quantity = (int) $locked->quantity_on_hand;
            if ($quantity > 0) {
                $this->change($actor, $locked, -$quantity, $reason, StockMovementType::WriteOff, 'pharmacy.stock.written_off');
            }
            $locked->refresh();
            $locked->is_active = false;
            $locked->save();

            return $locked;
        });
    }

    private function change(User $actor, MedicineBatch $batch, int $delta, string $reason, StockMovementType $type, string $action): MedicineBatch
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }
        if ($delta === 0) {
            throw ValidationException::withMessages(['quantity' => 'The change cannot be zero.']);
        }

        return DB::transaction(function () use ($actor, $batch, $delta, $reason, $type, $action) {
            $locked = MedicineBatch::query()->lockForUpdate()->findOrFail($batch->id);
            if ($locked->quantity_on_hand + $delta < 0) {
                throw ValidationException::withMessages(['quantity' => 'Stock cannot go below zero.']);
            }
            $locked->quantity_on_hand += $delta;
            $locked->save();
            $this->ledger($locked, $type, $delta, $reason, $actor, null, null);
            audit($action, $locked, $reason, ['delta' => $delta, 'balance_after' => $locked->quantity_on_hand]);

            return $locked;
        });
    }

    private function ledger(MedicineBatch $batch, StockMovementType $type, int $quantity, ?string $reason, User $actor, ?string $refType, ?int $refId): void
    {
        StockMovement::create([
            'branch_id' => $batch->branch_id,
            'medicine_batch_id' => $batch->id,
            'type' => $type,
            'quantity' => $quantity,
            'balance_after' => $batch->quantity_on_hand,
            'reason' => $reason,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'user_id' => $actor->id,
            'occurred_at' => now(),
        ]);
    }
}
