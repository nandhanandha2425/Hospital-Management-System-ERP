<?php

namespace App\Services\Lab;

use App\Enums\LabItemStatus;
use App\Enums\LabPriority;
use App\Enums\LabResultStatus;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\LabTest;
use App\Models\User;
use App\Services\Consultations\ClinicalPresenter;
use App\Services\Rbac\Approvals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Props for the lab results pages: hms/lab/ResultEntry, hms/lab/ApprovalQueue,
 * hms/lab/ResultShow and the doctor's hms/lab/MyResults. Branch scoping comes
 * from the models' global scope.
 */
class ResultPages
{
    private const LIMIT = 200;

    public function __construct(
        private readonly ResultPresenter $presenter,
        private readonly ResultFlagger $flagger,
        private readonly ResultService $results,
    ) {}

    /** @return array<string, mixed> */
    public function entry(): array
    {
        $items = LabOrderItem::query()
            ->where('status', LabItemStatus::Received->value)
            ->with(['order.patient', 'order.orderer', 'test', 'results.returner'])
            ->orderBy('received_at')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        $rows = $this->urgentFirst($items)->map(function (LabOrderItem $item) {
            $test = $item->test;
            $returned = $item->results->where('status', LabResultStatus::Returned)->sortByDesc('version')->first();

            return [
                ...$this->presenter->itemBrief($item),
                'patient' => ClinicalPresenter::patientBrief($item->order->patient),
                'received_at' => ClinicalPresenter::iso($item->received_at),
                'test' => $this->testBrief($test),
                'returned' => $returned ? [
                    'version' => $returned->version,
                    'value' => $returned->value,
                    'reason' => $returned->return_reason,
                    'returned_by' => $returned->returner?->name,
                    'returned_at' => ClinicalPresenter::iso($returned->returned_at),
                ] : null,
                'store_url' => route('lab.results.store', $item, false),
            ];
        });

        return ['items' => $rows->values()->all(), 'generated_at' => ClinicalPresenter::iso(now())];
    }

    /** @return array<string, mixed> */
    public function approvalQueue(User $viewer): array
    {
        $results = LabResult::query()
            ->where('status', LabResultStatus::Entered->value)
            ->with(['item.order.patient', 'item.order.orderer', 'item.results', 'enterer'])
            ->orderBy('entered_at')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        $rows = $results->map(function (LabResult $result) use ($viewer) {
            $item = $result->item;
            $current = $this->results->currentApproved($item);
            $own = (int) $result->entered_by === (int) $viewer->id;

            return [
                ...$this->presenter->itemBrief($item),
                'patient' => ClinicalPresenter::patientBrief($item->order->patient),
                'result' => $this->presenter->version($result),
                'entered_by_me' => $own,
                'can_approve' => ! $own && Approvals::canApproveLabResult($viewer, (int) $result->entered_by),
                'previous' => $current ? $this->presenter->version($current->loadMissing(['enterer', 'approver', 'releaser'])) : null,
                'approve_url' => route('lab.results.approve', $result, false),
                'return_url' => route('lab.results.return', $result, false),
            ];
        });

        $order = fn (array $row) => [$row['priority'] === LabPriority::Urgent->value ? 0 : 1, $row['result']['critical'] ? 0 : 1];

        return [
            'results' => $rows->sortBy($order)->values()->all(),
            'generated_at' => ClinicalPresenter::iso(now()),
        ];
    }

    /**
     * Single item page. Clinicians get the current approved version only
     * (null when none: the controller turns that into a 404).
     *
     * @return array<string, mixed>|null
     */
    public function show(LabOrderItem $item, User $viewer): ?array
    {
        $item->load(['order.patient', 'order.orderer', 'order.encounter:id,doctor_id', 'test', 'results.enterer', 'results.approver', 'results.releaser', 'results.returner']);
        $laboratory = ResultService::seesAllVersions($viewer);
        $approved = $this->results->currentApproved($item);

        if (! $laboratory && $approved === null) {
            return null;
        }

        $base = [
            'patient' => ClinicalPresenter::patientBrief($item->order->patient),
            'view' => $laboratory ? 'laboratory' : 'clinician',
        ];

        if (! $laboratory) {
            return [...$base, 'item' => $this->presenter->clinicianItem($item, $approved, $viewer)];
        }

        $canAmend = $item->status === LabItemStatus::Approved
            && $approved !== null
            && $viewer->hasPermission('lab.results.enter');

        return [
            ...$base,
            'item' => $this->presenter->laboratoryItem($item),
            'test' => $this->testBrief($item->test),
            'amend_url' => $canAmend ? route('lab.results.amend', $item, false) : null,
        ];
    }

    /**
     * The treating doctor's results inbox: approved results of their patients
     * that are not yet released to the patient (critical first, then newest),
     * and what they released in the last 30 days.
     *
     * @return array<string, mixed>
     */
    public function doctorInbox(User $doctor): array
    {
        $id = (int) $doctor->getKey();
        $mine = fn (Builder $order) => $order->where(fn (Builder $q) => $q
            ->where('ordered_by', $id)
            ->orWhereHas('encounter', fn (Builder $e) => $e->where('doctor_id', $id))
            ->orWhere(fn (Builder $coverage) => $coverage
                ->where('release_covering_doctor_id', $id)
                ->where('release_coverage_until', '>', now())));

        $query = fn () => LabResult::query()
            ->where('status', LabResultStatus::Approved->value)
            ->whereHas('item.order', $mine)
            ->with(['item.order.patient', 'item.order.orderer', 'item.order.encounter:id,doctor_id', 'item.results', 'enterer', 'approver', 'releaser']);

        $row = fn (LabResult $r) => [
            ...$this->presenter->clinicianItem($r->item, $r, $doctor),
            'patient' => ClinicalPresenter::patientBrief($r->item->order->patient),
        ];

        $waiting = $query()->whereNull('released_at')->orderByDesc('approved_at')->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map($row)
            ->sortBy(fn (array $r) => $r['result']['critical'] ? 0 : 1)
            ->values();

        $released = $query()->whereNotNull('released_at')->where('released_at', '>=', now()->subDays(30))
            ->orderByDesc('released_at')->orderByDesc('id')->limit(50)->get()
            ->map($row)
            ->values();

        return [
            'to_release' => $waiting->all(),
            'released' => $released->all(),
            'generated_at' => ClinicalPresenter::iso(now()),
        ];
    }

    /** @return array<string, mixed>|null */
    private function testBrief(?LabTest $test): ?array
    {
        if ($test === null) {
            return null;
        }

        return [
            'unit' => $test->unit,
            'ref_range' => $this->flagger->refRange($test),
            'is_numeric' => $test->is_numeric,
        ];
    }

    /**
     * @param  Collection<int, LabOrderItem>  $items
     * @return \Illuminate\Support\Collection<int, LabOrderItem>
     */
    private function urgentFirst(Collection $items): \Illuminate\Support\Collection
    {
        return $items->toBase()->sortBy(fn (LabOrderItem $i) => $i->order->priority === LabPriority::Urgent ? 0 : 1)->values();
    }
}
