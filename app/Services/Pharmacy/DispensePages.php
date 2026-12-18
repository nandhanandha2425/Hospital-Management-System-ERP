<?php

namespace App\Services\Pharmacy;

use App\Enums\PrescriptionDispenseStatus;
use App\Enums\PrescriptionStatus;
use App\Models\Dispensing;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Services\Opd\OpdClock;
use App\Services\Patients\PatientAge;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Read models for the pharmacy screens. Never exposes a patient's mobile number, address or
 * identity documents; the queue shows no name at all (UHID, age/sex and token only).
 */
class DispensePages
{
    /** Batches expiring within this many days are flagged "near expiry". */
    public const NEAR_EXPIRY_DAYS = 90;

    public function __construct(
        private readonly DispensingService $dispensing,
        private readonly OpdClock $clock,
    ) {}

    /** @return list<array<string, mixed>> */
    public function queue(?string $search): array
    {
        $search = trim((string) $search);
        $queue = [];
        Prescription::query()
            ->where('status', PrescriptionStatus::Active)
            ->whereNotNull('signed_at')
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $q) use ($search) {
                    $q->whereHas('patient', fn (Builder $p) => $p->where('uhid', 'like', $search.'%'));
                    if (ctype_digit($search)) {
                        $q->orWhereHas('encounter', fn (Builder $e) => $e->where('token_no', (int) $search));
                    }
                });
            })
            ->with(['patient:id,uhid,dob,age_years_approx,gender,created_at', 'doctor:id,name', 'encounter:id,token_no,token_date'])
            ->withCount('items')
            ->orderBy('created_at')->orderBy('id')
            ->chunk(200, function (Collection $prescriptions) use (&$queue) {
                $statuses = $this->dispensing->statuses($prescriptions);

                $pending = $prescriptions
                    ->filter(fn (Prescription $p) => $statuses[$p->id] !== PrescriptionDispenseStatus::Complete)
                    ->map(fn (Prescription $p) => [
                        'id' => $p->id,
                        'prescribed_at' => $p->created_at?->toIso8601String(),
                        'status' => $statuses[$p->id]->value,
                        'item_count' => (int) $p->items_count,
                        'doctor' => $p->doctor?->name,
                        'token_no' => $p->encounter?->token_no,
                        'token_date' => $p->encounter?->token_date?->toDateString(),
                        ...$this->patientSummary($p->patient),
                    ]);
                array_push($queue, ...$pending->values()->all());
            });

        return $queue;
    }

    /** @return array<string, mixed> */
    public function prescription(Prescription $prescription): array
    {
        $prescription->loadMissing(['patient', 'doctor:id,name', 'encounter:id,token_no,token_date']);
        $items = $prescription->items()->get();
        $dispensed = $this->dispensing->dispensedTotals($items->pluck('id'));
        $medicineIds = $items->map(fn (PrescriptionItem $i) => $this->dispensing->medicineId($i))->filter()->unique()->values();
        $medicines = Medicine::query()->whereIn('id', $medicineIds)->get()->keyBy('id');
        $batches = MedicineBatch::query()->whereIn('medicine_id', $medicineIds)->where('is_active', true)->where('quantity_on_hand', '>', 0)
            ->orderBy('expiry_date')->orderBy('id')->get()->groupBy('medicine_id');
        $today = $this->clock->today();

        return [
            'prescription' => [
                'id' => $prescription->id,
                'prescribed_at' => $prescription->created_at?->toIso8601String(),
                'doctor' => $prescription->doctor?->name,
                'advice' => $prescription->advice,
                'token_no' => $prescription->encounter?->token_no,
                'status' => $this->dispensing->status($prescription)->value,
                'blocked_reason' => $this->dispensing->blockedReason($prescription),
                'patient' => [...$this->patientSummary($prescription->patient), 'name' => $prescription->patient?->name],
            ],
            'catalogue' => $items->contains(fn (PrescriptionItem $item) => $this->dispensing->medicineId($item) === null)
                ? Medicine::query()->where('branch_id', $prescription->branch_id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'strength', 'form'])
                : [],
            'items' => $items->map(function (PrescriptionItem $item) use ($dispensed, $medicines, $batches, $today) {
                $medicineId = $this->dispensing->medicineId($item);
                $medicine = $medicineId === null ? null : $medicines->get($medicineId);
                $prescribed = $this->dispensing->prescribedQuantity($item);
                $given = $dispensed[$item->id] ?? 0;
                $remaining = $prescribed === null ? null : max(0, $prescribed - $given);
                $stock = $this->stock($medicineId === null ? collect() : $batches->get($medicineId, collect()), $today, $remaining);

                return [
                    'id' => $item->id,
                    'medicine_name' => $item->medicine_name,
                    'strength' => $item->strength,
                    'form' => $item->form,
                    'dose' => $item->dose,
                    'frequency' => $item->frequency,
                    'duration_days' => $item->duration_days,
                    'route' => $item->route,
                    'instructions' => $item->instructions,
                    'free_text' => $item->medicine_id === null,
                    'medicine' => $medicine === null ? null : ['id' => $medicine->id, 'name' => $medicine->name, 'strength' => $medicine->strength, 'form' => $medicine->form],
                    'prescribed' => $prescribed,
                    'prescribed_entered' => $this->dispensing->quantityWasEntered($item),
                    'dispensed' => $given,
                    'remaining' => $remaining,
                    ...$stock,
                ];
            })->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function slip(Dispensing $dispensing): array
    {
        $dispensing->loadMissing(['items.medicine:id,name,strength,form', 'items.batch:id,batch_no,expiry_date', 'items.prescriptionItem', 'patient', 'dispenser:id,name', 'prescription.doctor:id,name', 'branch:id,name,code']);
        $lines = $dispensing->items->map(fn ($line) => [
            'id' => $line->id,
            'medicine' => trim($line->medicine->name.' '.($line->medicine->strength ?? '')),
            'form' => $line->medicine->form,
            'prescribed_as' => $line->prescriptionItem->medicine_name,
            'dose' => $line->prescriptionItem->dose,
            'frequency' => $line->prescriptionItem->frequency,
            'route' => $line->prescriptionItem->route,
            'duration_days' => $line->prescriptionItem->duration_days,
            'instructions' => $line->prescriptionItem->instructions,
            'batch_no' => $line->batch->batch_no,
            'expiry_date' => $line->batch->expiry_date?->toDateString(),
            'quantity' => $line->quantity,
            'unit_price_paise' => $line->unit_price_paise,
            'line_total_paise' => $line->line_total_paise,
        ])->values();

        return [
            'dispensing' => [
                'id' => $dispensing->id,
                'prescription_id' => $dispensing->prescription_id,
                'dispensed_at' => $dispensing->dispensed_at->toIso8601String(),
                'dispensed_by' => $dispensing->dispenser?->name,
                'doctor' => $dispensing->prescription?->doctor?->name,
                'branch' => $dispensing->branch?->name,
                'patient' => [...$this->patientSummary($dispensing->patient), 'name' => $dispensing->patient?->name],
                'total_paise' => (int) $lines->sum('line_total_paise'),
                'status' => $this->dispensing->status($dispensing->prescription)->value,
            ],
            'lines' => $lines->all(),
        ];
    }

    /** @return array{uhid: ?string, age: ?string, sex: ?string} */
    private function patientSummary(?Patient $patient): array
    {
        return [
            'uhid' => $patient?->uhid,
            'age' => $patient === null ? null : PatientAge::label($patient->dob, $patient->age_years_approx, $patient->created_at),
            'sex' => $patient?->gender?->value,
        ];
    }

    /**
     * Stock picture for one line: available unexpired units, the batches FEFO would use for the remaining
     * quantity, near-expiry warnings and expired units still on the shelf (never dispensed).
     *
     * @param  Collection<int, MedicineBatch>  $batches  active batches with stock, earliest expiry first
     * @return array<string, mixed>
     */
    private function stock($batches, string $today, ?int $remaining): array
    {
        $nearLimit = CarbonImmutable::parse($today)->addDays(self::NEAR_EXPIRY_DAYS)->toDateString();
        $usable = $batches->filter(fn (MedicineBatch $b) => $b->expiry_date->toDateString() > $today)->values();
        $expired = $batches->reject(fn (MedicineBatch $b) => $b->expiry_date->toDateString() > $today);

        $need = $remaining ?? 0;
        $plan = [];
        foreach ($usable as $batch) {
            if ($need <= 0) {
                break;
            }
            $take = min($need, $batch->quantity_on_hand);
            $plan[$batch->id] = $take;
            $need -= $take;
        }

        return [
            'available' => (int) $usable->sum('quantity_on_hand'),
            'expired_on_hand' => (int) $expired->sum('quantity_on_hand'),
            'batches' => $usable->map(fn (MedicineBatch $b) => [
                'id' => $b->id,
                'batch_no' => $b->batch_no,
                'expiry_date' => $b->expiry_date->toDateString(),
                'quantity_on_hand' => $b->quantity_on_hand,
                'unit_price_paise' => $b->unit_price_paise,
                'near_expiry' => $b->expiry_date->toDateString() <= $nearLimit,
                'fefo_take' => $plan[$b->id] ?? 0,
            ])->values()->all(),
        ];
    }
}
