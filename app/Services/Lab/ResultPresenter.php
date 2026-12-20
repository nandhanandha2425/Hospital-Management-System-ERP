<?php

namespace App\Services\Lab;

use App\Enums\LabFlag;
use App\Enums\LabResultStatus;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\User;
use App\Services\Consultations\ClinicalPresenter;

/**
 * Shapes lab items and result versions into page/JSON props. Ids are opaque
 * strings; times are ISO-8601. The clinician shape takes ONE approved
 * version; never pass it anything else. `released_*` says whether and by whom
 * that version was released to the patient portal.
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

    /**
     * The doctor's view of one approved version. With a viewer, it also says
     * whether that viewer may release it to the patient now (the button).
     *
     * @return array<string, mixed>
     */
    public function clinicianItem(LabOrderItem $item, LabResult $approved, ?User $viewer = null): array
    {
        if ($approved->status !== LabResultStatus::Approved) {
            throw new \LogicException('Clinicians may only be shown approved results.');
        }

        $canRelease = $viewer !== null && ResultService::canRelease($viewer, $item, $approved);

        return [
            ...$this->itemBrief($item),
            'correction_pending' => $item->results->contains(fn (LabResult $r) => $r->status === LabResultStatus::Entered),
            'viewed' => $item->doctor_viewed_at !== null,
            'result' => $this->version($approved),
            'released' => $approved->released_at !== null,
            'can_release' => $canRelease,
            'release_url' => $canRelease ? route('lab.results.release', $approved, false) : null,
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
            'released_by' => $result->released_by !== null ? $result->releaser?->name : null,
            'released_at' => ClinicalPresenter::iso($result->released_at),
            'returned_by' => $result->returner?->name,
            'returned_at' => ClinicalPresenter::iso($result->returned_at),
            'return_reason' => $result->return_reason,
        ];
    }
}
