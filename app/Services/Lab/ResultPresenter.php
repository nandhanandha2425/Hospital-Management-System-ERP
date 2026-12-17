<?php

namespace App\Services\Lab;

use App\Enums\LabFlag;
use App\Enums\LabResultStatus;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Services\Consultations\ClinicalPresenter;

/**
 * Shapes lab items and result versions into page/JSON props. Ids are opaque
 * strings; times are ISO-8601. The clinician shape takes ONE approved
 * version; never pass it anything else.
 */
final class ResultPresenter
{
    /** @return array<string, string> */
    public static function flagLabels(): array
    {
        return [
            LabFlag::Normal->value => 'Normal',
            LabFlag::Low->value => 'Low',
            LabFlag::High->value => 'High',
            LabFlag::CriticalLow->value => 'Critical low',
            LabFlag::CriticalHigh->value => 'Critical high',
            LabFlag::Abnormal->value => 'Abnormal',
        ];
    }

    public static function isCritical(LabFlag $flag): bool
    {
        return in_array($flag, [LabFlag::CriticalLow, LabFlag::CriticalHigh], true);
    }

    /** @return array<string, mixed> */
    public function clinicianItem(LabOrderItem $item, LabResult $approved): array
    {
        if ($approved->status !== LabResultStatus::Approved) {
            throw new \LogicException('Clinicians may only be shown approved results.');
        }

        return [
            ...$this->itemBrief($item),
            'correction_pending' => $item->results->contains(fn (LabResult $r) => $r->status === LabResultStatus::Entered),
            'viewed' => $item->doctor_viewed_at !== null,
            'result' => $this->version($approved),
        ];
    }

    /** @return array<string, mixed> */
    public function laboratoryItem(LabOrderItem $item): array
    {
        return [
            ...$this->itemBrief($item),
            'versions' => $item->results->sortByDesc('version')->map(fn (LabResult $r) => $this->version($r))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function itemBrief(LabOrderItem $item): array
    {
        return [
            'item_id' => (string) $item->id,
            'test_code' => $item->test_code,
            'test_name' => $item->test_name,
            'specimen' => $item->specimen,
            'accession_no' => $item->accession_no,
            'status' => $item->status->value,
            'priority' => $item->order->priority->value,
            'ordered_at' => ClinicalPresenter::iso($item->order->created_at),
            'ordered_by' => $item->order->orderer?->name,
            'show_url' => route('lab.results.show', $item, false),
        ];
    }

    /** @return array<string, mixed> */
    public function version(LabResult $result): array
    {
        return [
            'id' => (string) $result->id,
            'version' => $result->version,
            'status' => $result->status->value,
            'value' => $result->value,
            'unit' => $result->unit,
            'ref_range' => $result->ref_range,
            'flag' => $result->flag->value,
            'flag_label' => self::flagLabels()[$result->flag->value],
            'critical' => self::isCritical($result->flag),
            'comment' => $result->comment,
            'amended' => $result->version > 1 && $result->amend_reason !== null,
            'amend_reason' => $result->amend_reason,
            'entered_by' => $result->enterer?->name,
            'entered_at' => ClinicalPresenter::iso($result->entered_at),
            'approved_by' => $result->approver?->name,
            'approved_at' => ClinicalPresenter::iso($result->approved_at),
            'returned_by' => $result->returner?->name,
            'returned_at' => ClinicalPresenter::iso($result->returned_at),
            'return_reason' => $result->return_reason,
        ];
    }
}
