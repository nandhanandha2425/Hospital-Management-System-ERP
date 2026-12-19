<?php

namespace App\Services\Inpatient;

use App\Enums\AdmissionStatus;
use App\Models\Admission;
use App\Models\Bed;
use App\Models\Ward;
use App\Services\Patients\PatientPresenter;

/**
 * The response shapes of the ward screens. These arrays are HTTP payloads
 * (they carry patient names): never log them.
 */
class WardPresenter
{
    public function __construct(private readonly PatientPresenter $patients) {}

    /**
     * Everything the ward screen shows: beds by ward with their state, the
     * counts, and the admitted patients. Branch scoping is applied by the models.
     *
     * @return array{counts: array<string, int>, wards: list<array<string, mixed>>, admissions: list<array<string, mixed>>}
     */
    public function board(): array
    {
        $wards = Ward::query()->where('is_active', true)
            ->with(['beds' => fn ($q) => $q->orderBy('code'), 'beds.admission.patient'])
            ->orderBy('name')->get();

        $counts = ['total' => 0, 'available' => 0, 'occupied' => 0, 'out_of_service' => 0, 'admitted' => 0];
        $wardRows = [];
        foreach ($wards as $ward) {
            $beds = [];
            foreach ($ward->beds as $bed) {
                $state = $this->state($bed);
                $counts['total']++;
                $counts[$state]++;
                $beds[] = [
                    'id' => (int) $bed->getKey(),
                    'code' => $bed->code,
                    'state' => $state,
                    'admission_id' => $bed->occupied_by_admission_id,
                    'patient' => $bed->admission?->patient ? $this->patients->searchItem($bed->admission->patient) : null,
                ];
            }
            $wardRows[] = ['id' => (int) $ward->getKey(), 'name' => $ward->name, 'beds' => $beds];
        }

        $admissions = Admission::query()->where('status', AdmissionStatus::Admitted->value)
            ->with(['patient', 'currentBed.ward', 'attendingDoctor'])
            ->orderBy('admitted_at')->get();
        $counts['admitted'] = $admissions->count();

        return [
            'counts' => $counts,
            'wards' => $wardRows,
            'admissions' => $admissions->map(fn (Admission $a) => $this->admissionRow($a))->values()->all(),
        ];
    }

    /** Free beds, ward by ward: the choices on the admit and transfer forms. @return list<array<string, mixed>> */
    public function availableBeds(): array
    {
        return Bed::query()->where('is_active', true)->whereNull('occupied_by_admission_id')
            ->whereHas('ward', fn ($q) => $q->where('is_active', true))
            ->with('ward')->get()
            ->sortBy(fn (Bed $b) => $b->ward->name.'|'.str_pad($b->code, 10, '0', STR_PAD_LEFT))
            ->map(fn (Bed $b) => ['id' => (int) $b->getKey(), 'code' => $b->code, 'ward_id' => (int) $b->ward_id, 'ward_name' => $b->ward->name])
            ->values()->all();
    }

    /** @return array<string, mixed> */
    public function admissionRow(Admission $admission): array
    {
        $bed = $admission->currentBed;

        return [
            'id' => (int) $admission->getKey(),
            'status' => $admission->status->value,
            'patient' => $this->patients->searchItem($admission->patient),
            'ward_name' => $bed?->ward?->name,
            'bed_code' => $bed?->code,
            'admitted_at' => $admission->admitted_at->toIso8601String(),
            'days' => (int) max(1, $admission->admitted_at->startOfDay()->diffInDays(now()->startOfDay()) + 1),
            'attending_doctor' => $admission->attendingDoctor?->name,
        ];
    }

    private function state(Bed $bed): string
    {
        if (! $bed->is_active) {
            return 'out_of_service';
        }

        return $bed->occupied_by_admission_id === null ? 'available' : 'occupied';
    }
}
