<?php

namespace App\Services\Billing;

use App\Enums\ConsultationStatus;
use App\Enums\FeeStatus;
use App\Enums\InvoiceItemKind;
use App\Enums\InvoiceStatus;
use App\Enums\LabItemStatus;
use App\Enums\ServicePriceKind;
use App\Models\Consultation;
use App\Models\DispensingItem;
use App\Models\Encounter;
use App\Models\InvoiceItem;
use App\Models\LabOrderItem;
use App\Models\ServicePrice;

/**
 * Proposes the not-yet-billed lines of an encounter (docs/phase3-contract.md, Billing):
 *
 * - the consultation fee (source `encounter`), only once the consultation is signed and the fee is still pending,
 *   priced from service_prices (doctor's row, else the branch default);
 * - each lab order item that is not cancelled (source `lab_order_item`), priced per test;
 * - each dispensing item of the encounter (source `dispensing_item`), priced as dispensed.
 *
 * A source is "billed" while it sits on any invoice that is not cancelled. Callers that ADD lines
 * must hold the encounter row lock (InvoiceService does) so two drafts cannot take the same source.
 */
class InvoiceBuilder
{
    public const SOURCE_ENCOUNTER = 'encounter';

    public const SOURCE_LAB = 'lab_order_item';

    public const SOURCE_DISPENSING = 'dispensing_item';

    /**
     * Every candidate line of the encounter. `available` is false (with a `blocked` reason) when it cannot be billed now.
     *
     * @return list<array{key: string, source_type: string, source_id: int, kind: string, description: string, quantity: int, unit_price_paise: int, amount_paise: int, available: bool, blocked: ?string}>
     */
    public function candidates(Encounter $encounter): array
    {
        $lines = [];
        $billed = $this->billedSources($encounter);

        $consultation = Consultation::query()->where('encounter_id', $encounter->id)->first();
        $price = $this->consultationPrice($encounter);
        $blocked = match (true) {
            $encounter->fee_status === FeeStatus::Waived => 'Consultation fee was waived.',
            $consultation?->status !== ConsultationStatus::Signed => 'Available once the doctor signs the consultation.',
            $price === null => 'No consultation price is set. Ask an administrator to add one.',
            default => null,
        };
        if (! isset($billed[self::SOURCE_ENCOUNTER][$encounter->id]) && $encounter->fee_status !== FeeStatus::Paid) {
            $lines[] = $this->line(self::SOURCE_ENCOUNTER, $encounter->id, InvoiceItemKind::Consultation, $price?->label ?: 'Consultation fee', 1, $price?->price_paise ?? 0, $blocked);
        }

        $labItems = LabOrderItem::query()
            ->whereHas('order', fn ($q) => $q->where('encounter_id', $encounter->id))
            ->where('status', '!=', LabItemStatus::Cancelled->value)
            ->orderBy('id')->get();
        $labPrices = ServicePrice::query()->where('branch_id', $encounter->branch_id)->where('kind', ServicePriceKind::LabTest->value)
            ->where('is_active', true)->whereIn('ref_id', $labItems->pluck('lab_test_id')->all())->get()->keyBy('ref_id');
        foreach ($labItems as $item) {
            if (isset($billed[self::SOURCE_LAB][$item->id])) {
                continue;
            }
            $labPrice = $labPrices[$item->lab_test_id] ?? null;
            $lines[] = $this->line(self::SOURCE_LAB, $item->id, InvoiceItemKind::Lab, 'Lab: '.$item->test_name, 1, $labPrice?->price_paise ?? 0,
                $labPrice === null ? 'No price is set for this test. Ask an administrator to add one.' : null);
        }

        $dispensed = DispensingItem::query()
            ->whereHas('dispensing', fn ($q) => $q->where('encounter_id', $encounter->id))
            ->with('medicine:id,name,strength,form')->orderBy('id')->get();
        foreach ($dispensed as $item) {
            if (isset($billed[self::SOURCE_DISPENSING][$item->id])) {
                continue;
            }
            $name = trim(implode(' ', array_filter([$item->medicine?->name, $item->medicine?->strength, $item->medicine?->form])));
            $line = $this->line(self::SOURCE_DISPENSING, $item->id, InvoiceItemKind::Pharmacy, 'Pharmacy: '.($name ?: 'Medicine'), $item->quantity, $item->unit_price_paise, null);
            $line['amount_paise'] = (int) $item->line_total_paise;
            $lines[] = $line;
        }

        return $lines;
    }

    /** Candidate lines that can be billed now. */
    public function proposals(Encounter $encounter): array
    {
        return array_values(array_filter($this->candidates($encounter), fn ($line) => $line['available']));
    }

    /** The active consultation price for the encounter's doctor, else the branch default (ref_id null), else null. */
    public function consultationPrice(Encounter $encounter): ?ServicePrice
    {
        $prices = ServicePrice::query()->where('branch_id', $encounter->branch_id)->where('kind', ServicePriceKind::Consultation->value)
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('ref_id', $encounter->doctor_id)->orWhereNull('ref_id'))
            ->get();

        return $prices->firstWhere('ref_id', $encounter->doctor_id) ?? $prices->first(fn ($p) => $p->ref_id === null);
    }

    /**
     * Sources of this encounter already on a non-cancelled invoice.
     *
     * @return array<string, array<int, true>>
     */
    public function billedSources(Encounter $encounter): array
    {
        $labIds = LabOrderItem::query()->whereHas('order', fn ($q) => $q->where('encounter_id', $encounter->id))->pluck('id');
        $dispensingIds = DispensingItem::query()->whereHas('dispensing', fn ($q) => $q->where('encounter_id', $encounter->id))->pluck('id');

        $rows = InvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Cancelled->value))
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->where('source_type', self::SOURCE_ENCOUNTER)->where('source_id', $encounter->id))
                ->orWhere(fn ($w) => $w->where('source_type', self::SOURCE_LAB)->whereIn('source_id', $labIds))
                ->orWhere(fn ($w) => $w->where('source_type', self::SOURCE_DISPENSING)->whereIn('source_id', $dispensingIds)))
            ->get(['source_type', 'source_id']);

        $billed = [];
        foreach ($rows as $row) {
            $billed[$row->source_type][(int) $row->source_id] = true;
        }

        return $billed;
    }

    private function line(string $type, int $id, InvoiceItemKind $kind, string $description, int $quantity, int $unitPrice, ?string $blocked): array
    {
        return [
            'key' => $type.':'.$id,
            'source_type' => $type,
            'source_id' => $id,
            'kind' => $kind->value,
            'description' => mb_substr($description, 0, 200),
            'quantity' => $quantity,
            'unit_price_paise' => $unitPrice,
            'amount_paise' => $unitPrice * $quantity,
            'available' => $blocked === null,
            'blocked' => $blocked,
        ];
    }
}
