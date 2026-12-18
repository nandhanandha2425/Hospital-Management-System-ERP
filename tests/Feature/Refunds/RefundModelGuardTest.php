<?php

use App\Enums\RefundStatus;
use App\Models\Exceptions\ImmutableRefundException;
use App\Services\Billing\RefundService;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = refundWorld();
    $this->payment = refundPayment(refundInvoice(50000), 50000);
    refundActor($this->w['billing']);
    $this->requested = app(RefundService::class)->request($this->payment, $this->w['billing'], 10000, 'Synthetic overcharge');
});

it('freezes an approved refund: no update, no delete', function () {
    $refund = app(RefundService::class)->approve($this->requested, refundActor($this->w['admin']), 'cash');

    expect(fn () => $refund->update(['amount_paise' => 1]))->toThrow(ImmutableRefundException::class)
        ->and(fn () => $refund->update(['decision_note' => 'Changed later']))->toThrow(ImmutableRefundException::class)
        ->and(fn () => $refund->update(['status' => RefundStatus::Rejected]))->toThrow(ImmutableRefundException::class)
        ->and(fn () => $refund->update(['decided_by' => $this->w['admin2']->id]))->toThrow(ImmutableRefundException::class)
        ->and(fn () => $refund->delete())->toThrow(ImmutableRefundException::class);

    expect($refund->fresh()->amount_paise)->toBe(10000)->and($refund->fresh()->status)->toBe(RefundStatus::Approved);
});

it('freezes a rejected refund: no update, no delete', function () {
    $refund = app(RefundService::class)->reject($this->requested, refundActor($this->w['admin']), 'Duplicate request');

    expect(fn () => $refund->update([
        'status' => RefundStatus::Approved, 'refund_method' => 'cash', 'decision_note' => null,
    ]))->toThrow(ImmutableRefundException::class)
        ->and(fn () => $refund->delete())->toThrow(ImmutableRefundException::class);

    expect($refund->fresh()->status)->toBe(RefundStatus::Rejected);
});

it('never deletes a requested refund either', function () {
    expect(fn () => $this->requested->delete())->toThrow(ImmutableRefundException::class);
});

it('lets a requested refund change only its decision columns', function () {
    expect(fn () => $this->requested->update(['amount_paise' => 50000]))->toThrow(ImmutableRefundException::class)
        ->and(fn () => $this->requested->update(['reason' => 'Rewritten reason']))->toThrow(ImmutableRefundException::class)
        ->and(fn () => $this->requested->update(['requested_by' => $this->w['admin']->id]))->toThrow(ImmutableRefundException::class);
});

it('refuses a self-approval written straight through Eloquent', function () {
    expect(fn () => $this->requested->forceFill([
        'status' => RefundStatus::Approved,
        'decided_by' => $this->w['billing']->id,
        'decided_at' => now(),
        'refund_method' => 'cash',
    ])->save())->toThrow(ImmutableRefundException::class);

    expect($this->requested->fresh()->status)->toBe(RefundStatus::Requested);
});

it('refuses an approval without a method or a rejection without a note', function () {
    expect(fn () => $this->requested->forceFill([
        'status' => RefundStatus::Approved, 'decided_by' => $this->w['admin']->id, 'decided_at' => now(),
    ])->save())->toThrow(ImmutableRefundException::class);

    $fresh = $this->requested->fresh();
    expect(fn () => $fresh->forceFill([
        'status' => RefundStatus::Rejected, 'decided_by' => $this->w['admin']->id, 'decided_at' => now(), 'decision_note' => '  ',
    ])->save())->toThrow(ImmutableRefundException::class);
});

it('refuses creating a refund that is already approved by its requester', function () {
    expect(fn () => refundRow($this->payment, 1000, RefundStatus::Approved, $this->w['admin'], $this->w['admin']))
        ->toThrow(ImmutableRefundException::class);
});
