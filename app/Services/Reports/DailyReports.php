<?php

namespace App\Services\Reports;

use App\Enums\AdmissionEventType;
use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\Admission;
use App\Models\AdmissionEvent;
use App\Models\Bed;
use App\Models\Encounter;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\Opd\OpdClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The daily reports: OPD visits, admissions and discharges, bed occupancy, and
 * payments and refunds, one row per hospital-local day.
 *
 * Counts and rupee totals only: no patient names, UHIDs or other identifiers, so a
 * report can be shown, exported or screenshotted without exposing patient data.
 * Branch scoping comes from the models' global scope (the signed-in user's branches);
 * `$branchId` narrows it further to one of those branches and must already have been
 * checked against the user's branches by the caller.
 *
 * Day boundaries are the hospital's local day (OpdClock); stored times are UTC.
 * Money is integer paise (App\Services\Billing\Money formats it).
 */
class DailyReports
{
    /** Longest range one report may cover. */
    public const MAX_DAYS = 31;

    public function __construct(private readonly OpdClock $clock) {}

    /** Every report, in screen order. */
    public const SECTIONS = ['opd', 'admissions', 'occupancy', 'payments'];

    /**
     * Only the sections asked for are computed and returned, so a user who may see
     * the payments report alone never receives the clinical counts.
     *
     * @param  list<string>  $sections  any of self::SECTIONS
     * @return array{days: list<string>, opd?: array<string, mixed>, admissions?: array<string, mixed>, occupancy?: array<string, mixed>, payments?: array<string, mixed>}
     */
    public function build(string $from, string $to, ?int $branchId = null, array $sections = self::SECTIONS): array
    {
        $days = $this->days($from, $to);
        $report = ['days' => $days];

        foreach (array_intersect(self::SECTIONS, $sections) as $section) {
            $report[$section] = $this->{$section}($days, $branchId);
        }

        return $report;
    }

    /** @return list<string> hospital-local Y-m-d dates, oldest first */
    public function days(string $from, string $to): array
    {
        $tz = $this->clock->timezone();
        $day = CarbonImmutable::parse($from, $tz)->startOfDay();
        $end = CarbonImmutable::parse($to, $tz)->startOfDay();
        $days = [];

        while ($day <= $end && count($days) < self::MAX_DAYS) {
            $days[] = $day->toDateString();
            $day = $day->addDay();
        }

        return $days;
    }

    /* ------------------------------- OPD visits ------------------------------- */

    /**
     * One row per day by the day's check-ins (the token date). Cancelled check-ins are
     * shown on their own and are not counted as visits.
     *
     * @param  list<string>  $days
     * @return array<string, mixed>
     */
    private function opd(array $days, ?int $branchId): array
    {
        $rows = $this->blank($days, ['visits' => 0, 'appointments' => 0, 'walk_ins' => 0, 'completed' => 0, 'cancelled' => 0]);

        $query = Encounter::query()
            ->whereBetween('token_date', [$this->clock->storedDate($days[0]), $this->clock->storedDate(end($days))]);
        $this->forBranch($query, $branchId);

        foreach ($query->toBase()->get(['token_date', 'source', 'status']) as $e) {
            $day = substr((string) $e->token_date, 0, 10);
            if (! isset($rows[$day])) {
                continue;
            }
            if ($e->status === EncounterStatus::Cancelled->value) {
                $rows[$day]['cancelled']++;

                continue;
            }
            $rows[$day]['visits']++;
            $rows[$day][$e->source === EncounterSource::WalkIn->value ? 'walk_ins' : 'appointments']++;
            if ($e->status === EncounterStatus::Completed->value) {
                $rows[$day]['completed']++;
            }
        }

        return $this->shape($rows, ['visits', 'appointments', 'walk_ins', 'completed', 'cancelled']);
    }

    /* ------------------------ admissions and discharges ------------------------ */

    /**
     * Counted from the append-only admission history, by the day each event happened.
     *
     * @param  list<string>  $days
     * @return array<string, mixed>
     */
    private function admissions(array $days, ?int $branchId): array
    {
        $rows = $this->blank($days, ['admitted' => 0, 'transferred' => 0, 'discharged' => 0]);
        [$start] = $this->clock->dayBoundsUtc($days[0]);
        [, $end] = $this->clock->dayBoundsUtc(end($days));

        $query = AdmissionEvent::query()->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end);
        $this->forBranch($query, $branchId);

        foreach ($query->toBase()->get(['type', 'occurred_at']) as $event) {
            $day = $this->localDay($event->occurred_at);
            $key = match ($event->type) {
                AdmissionEventType::Admitted->value => 'admitted',
                AdmissionEventType::Transferred->value => 'transferred',
                AdmissionEventType::Discharged->value => 'discharged',
                default => null,
            };
            if ($key !== null && isset($rows[$day])) {
                $rows[$day][$key]++;
            }
        }

        return $this->shape($rows, ['admitted', 'transferred', 'discharged']);
    }

    /* ------------------------------ bed occupancy ------------------------------ */

    /**
     * Beds occupied at the end of each day (today: right now), against the beds in
     * service. The count of beds in service is today's: bed set-up history is not kept,
     * so a bed retired since then is not counted for past days.
     *
     * @param  list<string>  $days
     * @return array<string, mixed>
     */
    private function occupancy(array $days, ?int $branchId): array
    {
        [, $firstEnd] = $this->clock->dayBoundsUtc($days[0]);
        [, $lastEnd] = $this->clock->dayBoundsUtc(end($days));

        $query = Admission::query()->where('admitted_at', '<', $lastEnd)
            ->where(fn (Builder $q) => $q->whereNull('discharged_at')->orWhere('discharged_at', '>=', $firstEnd));
        $this->forBranch($query, $branchId);
        $stays = $query->toBase()->get(['admitted_at', 'discharged_at'])
            ->map(fn ($a) => [CarbonImmutable::parse($a->admitted_at, 'UTC'), $a->discharged_at ? CarbonImmutable::parse($a->discharged_at, 'UTC') : null]);

        $beds = Bed::query()->where('is_active', true);
        $this->forBranch($beds, $branchId);
        $inService = $beds->count();

        $rows = [];
        foreach ($days as $day) {
            [, $endOfDay] = $this->clock->dayBoundsUtc($day);
            $occupied = $stays->filter(fn (array $s) => $s[0] < $endOfDay && ($s[1] === null || $s[1] >= $endOfDay))->count();
            $rows[] = [
                'date' => $day,
                'occupied' => $occupied,
                'beds' => $inService,
                'percent' => $inService > 0 ? round($occupied * 100 / $inService, 1) : null,
            ];
        }

        $now = Bed::query()->where('is_active', true)->whereNotNull('occupied_by_admission_id');
        $this->forBranch($now, $branchId);
        $peak = collect($rows)->max('occupied') ?? 0;

        return [
            'rows' => $rows,
            'beds_in_service' => $inService,
            'occupied_now' => $now->count(),
            'peak' => $peak,
            'average_percent' => $inService > 0 && $rows ? round(collect($rows)->avg('occupied') * 100 / $inService, 1) : null,
        ];
    }

    /* --------------------------- payments and refunds --------------------------- */

    /**
     * Payments by the day they were received (per method) and approved refunds by the
     * day they were approved. Requested and rejected refunds move no money and are not
     * in the totals; the number still waiting for approval is shown separately.
     *
     * @param  list<string>  $days
     * @return array<string, mixed>
     */
    private function payments(array $days, ?int $branchId): array
    {
        $blank = ['payments' => 0, 'received_paise' => 0, 'cash_paise' => 0, 'card_paise' => 0, 'upi_paise' => 0, 'other_paise' => 0, 'refunds' => 0, 'refunded_paise' => 0];
        $rows = $this->blank($days, $blank);
        [$start] = $this->clock->dayBoundsUtc($days[0]);
        [, $end] = $this->clock->dayBoundsUtc(end($days));

        $payments = Payment::query()->where('received_at', '>=', $start)->where('received_at', '<', $end);
        $this->forBranch($payments, $branchId);
        foreach ($payments->toBase()->get(['received_at', 'method', 'amount_paise']) as $p) {
            $day = $this->localDay($p->received_at);
            if (! isset($rows[$day])) {
                continue;
            }
            $method = PaymentMethod::tryFrom((string) $p->method)?->value ?? 'other';
            $rows[$day]['payments']++;
            $rows[$day]['received_paise'] += (int) $p->amount_paise;
            $rows[$day][$method.'_paise'] += (int) $p->amount_paise;
        }

        $refunds = Refund::query()->where('status', RefundStatus::Approved->value)
            ->where('decided_at', '>=', $start)->where('decided_at', '<', $end);
        $this->forBranch($refunds, $branchId);
        foreach ($refunds->toBase()->get(['decided_at', 'amount_paise']) as $r) {
            $day = $this->localDay($r->decided_at);
            if (isset($rows[$day])) {
                $rows[$day]['refunds']++;
                $rows[$day]['refunded_paise'] += (int) $r->amount_paise;
            }
        }

        $waiting = Refund::query()->where('status', RefundStatus::Requested->value);
        $this->forBranch($waiting, $branchId);

        $shaped = $this->shape($rows, array_keys($blank));
        $shaped['rows'] = array_map(fn (array $row) => $row + ['net_paise' => $row['received_paise'] - $row['refunded_paise']], $shaped['rows']);
        $shaped['totals']['net_paise'] = $shaped['totals']['received_paise'] - $shaped['totals']['refunded_paise'];
        $shaped['refunds_awaiting_approval'] = $waiting->count();

        return $shaped;
    }

    /* --------------------------------- helpers --------------------------------- */

    /**
     * @param  list<string>  $days
     * @param  array<string, int>  $zero
     * @return array<string, array<string, int>>
     */
    private function blank(array $days, array $zero): array
    {
        return array_fill_keys($days, $zero);
    }

    /**
     * @param  array<string, array<string, int>>  $rows
     * @param  list<string>  $columns
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>}
     */
    private function shape(array $rows, array $columns): array
    {
        $totals = array_fill_keys($columns, 0);
        $list = [];
        foreach ($rows as $day => $values) {
            foreach ($columns as $column) {
                $totals[$column] += $values[$column];
            }
            $list[] = ['date' => $day] + $values;
        }

        return ['rows' => $list, 'totals' => $totals];
    }

    private function localDay(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone($this->clock->timezone())->toDateString();
    }

    /** @param  Builder<*>  $query */
    private function forBranch(Builder $query, ?int $branchId): void
    {
        if ($branchId !== null) {
            $query->where($query->getModel()->qualifyColumn('branch_id'), $branchId);
        }
    }
}
