<?php

namespace App\Services\Billing;

use App\Enums\ServicePriceKind;
use App\Models\LabTest;
use App\Models\ServicePrice;
use App\Models\User;
use App\Services\Rbac\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Price list for the acting branch (admin, `billing.prices.manage`):
 * consultation price per doctor plus a default (ref_id null), one price per lab
 * test, and free "other" price presets. Prices are integer paise.
 */
class PriceListService
{
    public function __construct(private readonly BranchContext $branches) {}

    /** @return array{branch_id: int, consultation: list<array<string, mixed>>, lab: list<array<string, mixed>>, other: list<array<string, mixed>>} */
    public function overview(User $actor): array
    {
        Gate::forUser($actor)->authorize('billing.prices.manage');
        $branchId = $this->branchId($actor);
        $prices = ServicePrice::query()->where('branch_id', $branchId)->orderBy('id')->get();
        $find = fn (ServicePriceKind $kind, ?int $refId) => $prices->first(fn (ServicePrice $p) => $p->kind === $kind && $p->ref_id === $refId);
        $row = fn (ServicePriceKind $kind, ?int $refId, string $name, ?ServicePrice $price) => [
            'kind' => $kind->value,
            'ref_id' => $refId,
            'id' => $price?->id,
            'name' => $name,
            'label' => $price?->label,
            'price_paise' => $price?->price_paise,
            'is_active' => $price?->is_active ?? true,
        ];

        $consultation = [$row(ServicePriceKind::Consultation, null, 'Default consultation fee', $find(ServicePriceKind::Consultation, null))];
        foreach ($this->doctors($branchId)->get(['id', 'name']) as $doctor) {
            $consultation[] = $row(ServicePriceKind::Consultation, $doctor->id, $doctor->name, $find(ServicePriceKind::Consultation, $doctor->id));
        }
        $lab = [];
        foreach (LabTest::query()->where('branch_id', $branchId)->orderBy('name')->get(['id', 'code', 'name']) as $test) {
            $lab[] = $row(ServicePriceKind::LabTest, $test->id, "{$test->code} {$test->name}", $find(ServicePriceKind::LabTest, $test->id));
        }
        $other = $prices->where('kind', ServicePriceKind::Other)->map(fn (ServicePrice $p) => $row(ServicePriceKind::Other, null, $p->label, $p))->values()->all();

        return ['branch_id' => $branchId, 'consultation' => $consultation, 'lab' => $lab, 'other' => $other];
    }

    /**
     * Creates or updates one price row.
     *
     * @param  array{kind: string, ref_id?: int|null, id?: int|null, label?: string|null, price_paise: int, is_active?: bool}  $data
     */
    public function upsert(User $actor, array $data): ServicePrice
    {
        Gate::forUser($actor)->authorize('billing.prices.manage');
        $branchId = $this->branchId($actor);
        $kind = ServicePriceKind::from($data['kind']);
        $refId = isset($data['ref_id']) ? (int) $data['ref_id'] : null;
        $price = (int) $data['price_paise'];
        if ($price < 0 || $price > Money::MAX_PAISE) {
            throw ValidationException::withMessages(['price' => 'Enter a valid price.']);
        }
        $label = trim((string) ($data['label'] ?? ''));

        return DB::transaction(function () use ($branchId, $kind, $refId, $price, $label, $data) {
            $existing = null;
            if ($kind === ServicePriceKind::Other) {
                if ($label === '') {
                    throw ValidationException::withMessages(['label' => 'Enter a name for the price.']);
                }
                $refId = null;
                if (! empty($data['id'])) {
                    $existing = ServicePrice::query()->where('branch_id', $branchId)->where('kind', $kind->value)->lockForUpdate()->find($data['id']);
                    abort_if($existing === null, 404);
                }
            } else {
                // Always validate ref_id (doctor / lab test of this branch), even when a label was typed.
                $default = $this->defaultLabel($branchId, $kind, $refId);
                $label = $label !== '' ? $label : $default;
                $existing = ServicePrice::query()->where('branch_id', $branchId)->where('kind', $kind->value)
                    ->where(fn ($q) => $refId === null ? $q->whereNull('ref_id') : $q->where('ref_id', $refId))
                    ->lockForUpdate()->first();
            }
            $previous = $existing?->price_paise;
            $values = ['label' => mb_substr($label, 0, 150), 'price_paise' => $price, 'is_active' => (bool) ($data['is_active'] ?? true)];
            if ($existing) {
                $existing->update($values);
            } else {
                $existing = ServicePrice::create(['branch_id' => $branchId, 'kind' => $kind, 'ref_id' => $refId, ...$values]);
            }
            audit('billing.price.updated', $existing, null, [
                'kind' => $kind->value,
                'ref_id' => $refId,
                'previous_price_paise' => $previous,
                'price_paise' => $price,
                'is_active' => $values['is_active'],
            ]);

            return $existing;
        }, 3);
    }

    private function defaultLabel(int $branchId, ServicePriceKind $kind, ?int $refId): string
    {
        if ($kind === ServicePriceKind::Consultation) {
            if ($refId === null) {
                return 'Consultation fee';
            }
            $doctor = $this->doctors($branchId)->find($refId);
            if ($doctor === null) {
                throw ValidationException::withMessages(['ref_id' => 'Choose a doctor of this branch.']);
            }

            return 'Consultation fee';
        }
        $test = $refId !== null ? LabTest::query()->where('branch_id', $branchId)->find($refId) : null;
        if ($test === null) {
            throw ValidationException::withMessages(['ref_id' => 'Choose a lab test of this branch.']);
        }

        return mb_substr($test->name, 0, 150);
    }

    /** @return Builder<User> */
    private function doctors(int $branchId): Builder
    {
        return User::query()->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.name', 'doctor'))
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $branchId))
            ->orderBy('name');
    }

    private function branchId(User $actor): int
    {
        $id = $this->branches->currentBranchId($actor);
        abort_if($id === null, 403);

        return $id;
    }
}
