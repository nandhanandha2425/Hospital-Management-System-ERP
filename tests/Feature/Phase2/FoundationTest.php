<?php

use App\Enums\LabItemStatus;
use App\Enums\LabResultStatus;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionItem;

it('builds the Phase 2 factories with consistent relations', function () {
    $prescription = Prescription::factory()->create();
    $item = PrescriptionItem::factory()->create(['prescription_id' => $prescription->id, 'branch_id' => $prescription->branch_id]);
    Medicine::factory()->create();

    expect($prescription->items)->toHaveCount(1)
        ->and($item->prescription->is($prescription))->toBeTrue()
        ->and($prescription->patient_id)->toBe($prescription->encounter->patient_id);

    $order = LabOrder::factory()->create();
    $labItem = LabOrderItem::factory()->create(['lab_order_id' => $order->id, 'branch_id' => $order->branch_id]);
    $result = LabResult::factory()->create(['lab_order_item_id' => $labItem->id, 'branch_id' => $order->branch_id]);

    expect($labItem->status)->toBe(LabItemStatus::Ordered)
        ->and($result->status)->toBe(LabResultStatus::Entered)
        ->and($order->items)->toHaveCount(1)
        ->and($labItem->results)->toHaveCount(1);
});

it('creates approved results whose approver differs from the entrant', function () {
    $result = LabResult::factory()->approved()->create();

    expect($result->approved_by)->not->toBe($result->entered_by);
});
