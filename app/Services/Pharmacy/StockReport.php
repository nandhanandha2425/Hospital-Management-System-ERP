<?php

namespace App\Services\Pharmacy;

use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Prescription;
use App\Services\Opd\OpdClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read side of pharmacy stock: stock list, expiry buckets and the dashboard counts.
 * Never changes stock (StockService is the only writer). All queries are branch-scoped
 * through the models. "Today" is the hospital-local date; a batch expiring today is expired
 * (StockService never dispenses it).
 */
class StockReport
{
    public function __construct(private readonly OpdClock $clock) {}

    public function threshold(): int
    {
        return max(0, (int) config('hms.pharmacy.low_stock_threshold', 20));
    }

    /** Hospital-local date shifted by $days, in the value Eloquent stores for dates. */
    private function stored(int $days = 0): string
    {
        return $this->clock->storedDate(CarbonImmutable::parse($this->clock->today(), 'UTC')->addDays($days)->toDateString());
    }

    /**
     * Medicines with total unexpired on-hand (active batches only). A medicine is "low" when it has been
     * stocked before (has a batch) and its unexpired on-hand is below the threshold; never-stocked
     * medicines show as not stocked, not low.
     *
     * @return Builder<Medicine>
     */
    public function medicinesQuery(?string $search = null, bool $lowOnly = false): Builder
    {
        $onHand = MedicineBatch::query()->selectRaw('coalesce(sum(quantity_on_hand), 0)')
            ->whereColumn('medicine_id', 'medicines.id')
            ->where('is_active', true)
            ->where('expiry_date', '>', $this->stored());
        $everStocked = MedicineBatch::query()->selectRaw('count(*)')->whereColumn('medicine_id', 'medicines.id');

        $query = Medicine::query()->where('is_active', true)
            ->select('medicines.*')
            ->selectSub($onHand, 'on_hand')
            ->selectSub($everStocked, 'batch_count');

        if ($search !== null && trim($search) !== '') {
            $like = '%'.addcslashes(trim($search), '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('generic_name', 'like', $like));
        }

        if ($lowOnly) {
            $sub = $onHand->toBase();
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('medicine_batches')->whereColumn('medicine_batches.medicine_id', 'medicines.id'))
                ->whereRaw('('.$sub->toSql().') < ?', [...$sub->getBindings(), $this->threshold()]);
        }

        return $query->orderBy('name')->orderBy('id');
    }

    /** @return LengthAwarePaginator<int, Medicine> */
    public function medicines(?string $search, bool $lowOnly, int $perPage = 25): LengthAwarePaginator
    {
        return $this->medicinesQuery($search, $lowOnly)->paginate($perPage)->withQueryString();
    }

    public function lowStockCount(): int
    {
        return $this->medicinesQuery(null, true)->toBase()->getCountForPagination();
    }

    /**
     * Batches with stock that expire after today and within $days days (dispensable now, expiring soon).
     *
     * @return Builder<MedicineBatch>
     */
    public function expiringBatches(int $days): Builder
    {
        return MedicineBatch::query()->where('is_active', true)->where('quantity_on_hand', '>', 0)
            ->where('expiry_date', '>', $this->stored())
            ->where('expiry_date', '<=', $this->stored($days))
            ->orderBy('expiry_date')->orderBy('id');
    }

    /**
     * Batches that are already expired (today counts) and still hold stock, active or quarantined.
     *
     * @return Builder<MedicineBatch>
     */
    public function expiredBatches(): Builder
    {
        return MedicineBatch::query()->where('quantity_on_hand', '>', 0)
            ->where('expiry_date', '<=', $this->stored())
            ->orderBy('expiry_date')->orderBy('id');
    }

    /** Active prescriptions of the branch with no dispensing at all yet. */
    public function prescriptionsWaiting(): int
    {
        return Prescription::query()->where('status', 'active')->whereNotNull('signed_at')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('dispensings')->whereColumn('dispensings.prescription_id', 'prescriptions.id'))
            ->count();
    }
}
