<?php

namespace App\Services\Billing;

use App\Services\Opd\OpdClock;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Invoice (INV) and receipt (RCT) numbers: `INV/2026/000012`, where 2026 is the
 * start year of the Indian financial year (1 April to 31 March) on the
 * hospital-local date. One `invoice_counters` row per branch, series and FY,
 * row-locked for the increment. Must run inside the caller's transaction so a
 * rolled-back issue/payment also rolls back its number (numbers are never reused).
 *
 * The counter row is created with an upsert that never resets `last_no`, then
 * read with lockForUpdate; the affected-row count of the upsert is never used
 * (MySQL reports 0/1/2 for the same outcome).
 */
class NumberSequence
{
    public const INVOICE = 'INV';

    public const RECEIPT = 'RCT';

    public function __construct(private readonly OpdClock $clock) {}

    /** Starting year of the Indian financial year containing the hospital-local date. */
    public function fiscalYear(?CarbonInterface $at = null): int
    {
        $local = ($at ?? $this->clock->now())->copy()->setTimezone($this->clock->timezone());

        return $local->month >= 4 ? $local->year : $local->year - 1;
    }

    public function next(int $branchId, string $series, ?CarbonInterface $at = null): string
    {
        if (! in_array($series, [self::INVOICE, self::RECEIPT], true)) {
            throw new LogicException("Unknown number series {$series}.");
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Number sequences must be taken inside a transaction.');
        }
        $year = $this->fiscalYear($at);
        $key = ['branch_id' => $branchId, 'series' => $series, 'fiscal_year' => $year];
        $now = now();
        DB::table('invoice_counters')->upsert([...$key, 'last_no' => 0, 'created_at' => $now, 'updated_at' => $now], array_keys($key), ['updated_at']);
        $row = DB::table('invoice_counters')->where($key)->lockForUpdate()->first();
        $next = (int) $row->last_no + 1;
        if ($next > 999_999) {
            throw new LogicException("The {$series} sequence for {$year} is full.");
        }
        DB::table('invoice_counters')->where('id', $row->id)->update(['last_no' => $next, 'updated_at' => $now]);

        return sprintf('%s/%d/%06d', $series, $year, $next);
    }
}
