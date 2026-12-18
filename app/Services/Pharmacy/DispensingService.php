<?php

namespace App\Services\Pharmacy;

use App\Enums\PrescriptionDispenseStatus;
use App\Enums\PrescriptionStatus;
use App\Models\Dispensing;
use App\Models\DispensingItem;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Hands medicines to the patient against a prescription (docs/dispensing.md).
 *
 * Everything happens in ONE transaction under a row lock on the prescription, so two pharmacists
 * cannot dispense the same line twice: the already-dispensed totals are read under that lock, the
 * stock is taken through StockService::consume (FEFO, batch row locks, ledger rows) and the
 * dispensing rows are written. Any refusal rolls back stock, ledger, dispensing and audit rows together.
 *
 * Every write path (dispense, mapItem) locks the prescription row first, in that order, to avoid deadlocks.
 */
class DispensingService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly QuantityCalculator $calculator,
    ) {}

    /**
     * @param  list<array{prescription_item_id: int, quantity: int, prescribed_quantity?: ?int}>  $lines  lines with quantity 0 are skipped
     */
    public function dispense(User $actor, Prescription $prescription, array $lines, ?string $idempotencyKey = null): Dispensing
    {
        $this->authorize($actor, $prescription);

        return DB::transaction(function () use ($actor, $prescription, $lines, $idempotencyKey) {
            $locked = $this->lockDispensable($prescription);
            // A repeated click or a retried request carries the same key: return the first handover, dispense nothing more.
            if ($idempotencyKey !== null && ($existing = Dispensing::query()->where('prescription_id', $locked->id)->where('idempotency_key', $idempotencyKey)->first()) !== null) {
                return $existing;
            }
            $items = PrescriptionItem::query()->where('prescription_id', $locked->id)->orderBy('position')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // Use a current read even when an enclosing MySQL transaction already has a snapshot.
            $dispensed = DispensingItem::query()->whereIn('prescription_item_id', $items->keys())
                ->lockForUpdate()->get(['prescription_item_id', 'quantity'])
                ->groupBy('prescription_item_id')->map->sum('quantity');

            $plan = [];
            $seen = [];
            foreach (array_values($lines) as $index => $line) {
                $itemId = (int) ($line['prescription_item_id'] ?? 0);
                $quantity = (int) ($line['quantity'] ?? 0);
                $key = "items.{$index}";
                if (! $items->has($itemId)) {
                    throw ValidationException::withMessages(["{$key}.prescription_item_id" => 'This line is not on the prescription.']);
                }
                if (isset($seen[$itemId])) {
                    throw ValidationException::withMessages(["{$key}.prescription_item_id" => 'A line can appear only once per dispensing.']);
                }
                $seen[$itemId] = true;
                if ($quantity === 0) {
                    continue;
                }
                if ($quantity < 1 || $quantity > QuantityCalculator::MAX) {
                    throw ValidationException::withMessages(["{$key}.quantity" => 'Enter a quantity from 1 to '.QuantityCalculator::MAX.'.']);
                }

                /** @var PrescriptionItem $item */
                $item = $items[$itemId];
                $medicineId = $this->medicineId($item);
                if ($medicineId === null) {
                    throw ValidationException::withMessages(["{$key}.quantity" => 'Map this free-text line to a catalogue medicine before dispensing it.']);
                }
                if (isset($line['medicine_id']) && (int) $line['medicine_id'] !== $medicineId) {
                    throw ValidationException::withMessages(["{$key}.medicine_id" => 'The catalogue mapping changed. Refresh and review the medicine before dispensing.']);
                }
                $medicine = Medicine::query()->where('branch_id', $locked->branch_id)->find($medicineId);
                if ($medicine === null) {
                    throw ValidationException::withMessages(["{$key}.quantity" => 'The medicine is not in this branch catalogue.']);
                }

                $prescribed = $this->prescribedQuantity($item) ?? $this->enterPrescribedQuantity($actor, $item, $line['prescribed_quantity'] ?? null, "{$key}.prescribed_quantity");
                $remaining = max(0, $prescribed - ($dispensed[$itemId] ?? 0));
                if ($quantity > $remaining) {
                    throw ValidationException::withMessages(["{$key}.quantity" => "Only {$remaining} remaining of the prescribed {$prescribed}."]);
                }

                $plan[] = ['item' => $item, 'medicine' => $medicine, 'quantity' => $quantity];
            }

            if ($plan === []) {
                throw ValidationException::withMessages(['items' => 'Enter a quantity for at least one line.']);
            }

            $dispensing = Dispensing::query()->create([
                'branch_id' => $locked->branch_id,
                'prescription_id' => $locked->id,
                'patient_id' => $locked->patient_id,
                'encounter_id' => $locked->encounter_id,
                'dispensed_by' => $actor->id,
                'dispensed_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);

            $rows = 0;
            $units = 0;
            foreach ($plan as $entry) {
                foreach ($this->stock->consume($actor, $entry['medicine'], $entry['quantity'], 'dispensing', $dispensing->id) as $allocation) {
                    $price = (int) $allocation['batch']->unit_price_paise;
                    DispensingItem::query()->create([
                        'branch_id' => $locked->branch_id,
                        'dispensing_id' => $dispensing->id,
                        'prescription_item_id' => $entry['item']->id,
                        'medicine_id' => $entry['medicine']->id,
                        'medicine_batch_id' => $allocation['batch']->id,
                        'quantity' => $allocation['quantity'],
                        'unit_price_paise' => $price,
                        'line_total_paise' => $price * $allocation['quantity'],
                    ]);
                    $rows++;
                    $units += $allocation['quantity'];
                }
            }

            audit('pharmacy.dispensed', $dispensing, null, [
                'prescription_id' => $locked->id,
                'dispensing_id' => $dispensing->id,
                'item_count' => count($plan),
                'batch_line_count' => $rows,
                'unit_count' => $units,
            ]);

            return $dispensing->load('items');
        });
    }

    /** Map a free-text prescription line to a catalogue medicine. The doctor's text stays in `medicine_name`. */
    public function mapItem(User $actor, PrescriptionItem $item, Medicine $medicine): PrescriptionItem
    {
        $prescription = Prescription::query()->findOrFail($item->prescription_id);
        $this->authorize($actor, $prescription);

        return DB::transaction(function () use ($actor, $prescription, $item, $medicine) {
            $locked = $this->lockDispensable($prescription);
            $line = PrescriptionItem::query()->where('prescription_id', $locked->id)->lockForUpdate()->findOrFail($item->id);
            if ($line->medicine_id !== null) {
                throw ValidationException::withMessages(['medicine_id' => 'This line is already a catalogue medicine.']);
            }
            $medicine = Medicine::query()->lockForUpdate()->findOrFail($medicine->id);
            if ((int) $medicine->branch_id !== (int) $locked->branch_id || ! $medicine->is_active) {
                throw ValidationException::withMessages(['medicine_id' => 'Choose an active medicine from this branch catalogue.']);
            }
            if (DispensingItem::query()->where('prescription_item_id', $line->id)->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages(['medicine_id' => 'This line has already been dispensed and can no longer be re-mapped.']);
            }

            $previous = $line->mapped_medicine_id;
            $line->forceFill(['mapped_medicine_id' => $medicine->id, 'mapped_by' => $actor->id, 'mapped_at' => now()])->save();
            audit('pharmacy.item.mapped', $line, null, [
                'prescription_id' => $locked->id,
                'prescription_item_id' => $line->id,
                'medicine_id' => $medicine->id,
                'previous_medicine_id' => $previous,
            ]);

            return $line;
        });
    }

    /** The catalogue medicine a line is dispensed as: the doctor's choice, otherwise the pharmacist's mapping. */
    public function medicineId(PrescriptionItem $item): ?int
    {
        $id = $item->medicine_id ?? $item->getAttribute('mapped_medicine_id');

        return $id === null ? null : (int) $id;
    }

    /** Derived from dose/frequency/duration, otherwise the total the pharmacist entered, otherwise null (not known yet). */
    public function prescribedQuantity(PrescriptionItem $item): ?int
    {
        $derived = $this->calculator->prescribed($item->dose, $item->frequency, $item->duration_days);
        $entered = $item->getAttribute('dispense_quantity');

        return $derived ?? ($entered === null ? null : (int) $entered);
    }

    /** True when the prescribed quantity came from the pharmacist rather than the calculator. */
    public function quantityWasEntered(PrescriptionItem $item): bool
    {
        return $this->calculator->prescribed($item->dose, $item->frequency, $item->duration_days) === null
            && $item->getAttribute('dispense_quantity') !== null;
    }

    /**
     * Units already dispensed per prescription item id.
     *
     * @param  iterable<int>  $itemIds
     * @return array<int, int>
     */
    public function dispensedTotals(iterable $itemIds): array
    {
        $ids = collect($itemIds)->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        return DispensingItem::query()->whereIn('prescription_item_id', $ids)
            ->groupBy('prescription_item_id')
            ->selectRaw('prescription_item_id, SUM(quantity) as total')
            ->pluck('total', 'prescription_item_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    public function status(Prescription $prescription): PrescriptionDispenseStatus
    {
        return $this->statuses(collect([$prescription]))[$prescription->id];
    }

    /**
     * none = nothing dispensed; complete = every line fully dispensed; partial otherwise.
     * A line whose prescribed quantity is not known yet is never complete.
     *
     * @param  Collection<int, Prescription>  $prescriptions
     * @return array<int, PrescriptionDispenseStatus>
     */
    public function statuses(Collection $prescriptions): array
    {
        $items = PrescriptionItem::query()->whereIn('prescription_id', $prescriptions->pluck('id'))->get()->groupBy('prescription_id');
        $dispensed = $this->dispensedTotals($items->flatten()->pluck('id'));

        return $prescriptions->mapWithKeys(function (Prescription $prescription) use ($items, $dispensed) {
            $lines = $items->get($prescription->id, collect());
            $total = 0;
            $complete = $lines->isNotEmpty();
            foreach ($lines as $line) {
                $given = $dispensed[$line->id] ?? 0;
                $total += $given;
                $prescribed = $this->prescribedQuantity($line);
                if ($prescribed === null || $given < $prescribed) {
                    $complete = false;
                }
            }

            $status = match (true) {
                $total === 0 => PrescriptionDispenseStatus::None,
                $complete => PrescriptionDispenseStatus::Complete,
                default => PrescriptionDispenseStatus::Partial,
            };

            return [$prescription->id => $status];
        })->all();
    }

    /** A prescription can be dispensed when it is active and signed by the doctor. Null when it can. */
    public function blockedReason(Prescription $prescription): ?string
    {
        if ($prescription->status !== PrescriptionStatus::Active) {
            return 'This prescription was cancelled by the doctor and cannot be dispensed.';
        }
        if (! $prescription->isSigned()) {
            return 'The doctor has not signed this prescription yet. Dispense after it is signed.';
        }

        return null;
    }

    private function authorize(User $actor, Prescription $prescription): void
    {
        if (! Gate::forUser($actor)->allows('dispense', [Dispensing::class, $prescription])) {
            throw new AuthorizationException;
        }
    }

    private function lockDispensable(Prescription $prescription): Prescription
    {
        $locked = Prescription::query()->whereKey($prescription->id)->lockForUpdate()->firstOrFail();
        if (($reason = $this->blockedReason($locked)) !== null) {
            throw ValidationException::withMessages(['prescription' => $reason]);
        }

        return $locked;
    }

    /** Store the prescribed total the pharmacist entered for a line the calculator cannot read. Audited. */
    private function enterPrescribedQuantity(User $actor, PrescriptionItem $item, mixed $value, string $key): int
    {
        $quantity = filter_var($value, FILTER_VALIDATE_INT);
        if ($quantity === false || $quantity < 1 || $quantity > QuantityCalculator::MAX) {
            throw ValidationException::withMessages([$key => 'The prescribed quantity cannot be worked out from the dose and frequency. Enter the total to dispense (1 to '.QuantityCalculator::MAX.').']);
        }

        $item->forceFill(['dispense_quantity' => $quantity, 'dispense_quantity_by' => $actor->id, 'dispense_quantity_at' => now()])->save();
        audit('pharmacy.item.quantity_entered', $item, null, [
            'prescription_id' => $item->prescription_id,
            'prescription_item_id' => $item->id,
            'quantity' => $quantity,
        ]);

        return $quantity;
    }
}
