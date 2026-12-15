<?php

use App\Enums\EncounterStatus;
use App\Models\AuditLog;
use App\Models\Encounter;
use App\Services\Opd\OpdActionRejected;
use App\Services\Opd\QueueService;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\Feature\Opd\OpdFixtures;

uses(OpdFixtures::class);

beforeEach(function () {
    $this->setUpOpd();
    $this->actingAs($this->reception);
    $this->queue = app(QueueService::class);
});

/** Token numbers in queue order. */
function tokenOrder(QueueService $queue, $doctor): array
{
    return $queue->forDoctor($doctor, '2026-12-15')->pluck('token_no')->all();
}

it('orders by slot for on-time appointments and by arrival for walk-ins and late arrivals', function () {
    $this->seedFairnessQueue();

    expect(tokenOrder($this->queue, $this->doctor))->toBe([1, 2, 3, 4, 6, 5]);
});

it('puts in-consult first, then higher priority, and leaves out finished encounters', function () {
    $this->seedFairnessQueue();
    $this->queued(7, '09:55', null, ['status' => EncounterStatus::InConsult, 'started_at' => now()]);
    $this->queued(8, '09:00', null, ['status' => EncounterStatus::Completed]);
    $this->queued(9, '09:01', null, ['status' => EncounterStatus::Cancelled]);
    Encounter::query()->where('token_no', 6)->update(['queue_priority' => 5]);

    expect(tokenOrder($this->queue, $this->doctor))->toBe([7, 6, 1, 2, 3, 4, 5]);
});

it('keeps each doctor and each day separate', function () {
    $this->queued(1, '09:20');
    $other = $this->staff('doctor');
    $this->queued(1, '09:10', null, ['doctor_id' => $other->id]);
    $this->queued(1, '09:00', null, ['token_date' => '2026-12-14']);

    expect($this->queue->forDoctor($this->doctor, '2026-12-15'))->toHaveCount(1)
        ->and($this->queue->forDoctor($other, '2026-12-15'))->toHaveCount(1);
});

it('moves a waiting patient exactly one step up or down', function () {
    $this->seedFairnessQueue();
    $t4 = Encounter::query()->where('token_no', 4)->sole();

    $this->queue->move($t4, 'up', 'Elderly patient', $this->reception);
    expect(tokenOrder($this->queue, $this->doctor))->toBe([1, 2, 4, 3, 6, 5]);

    $this->queue->move($t4->fresh(), 'up', 'Elderly patient', $this->reception);
    expect(tokenOrder($this->queue, $this->doctor))->toBe([1, 4, 2, 3, 6, 5]);

    $this->queue->move($t4->fresh(), 'down', 'Asked to wait', $this->reception);
    expect(tokenOrder($this->queue, $this->doctor))->toBe([1, 2, 4, 3, 6, 5]);

    $t1 = Encounter::query()->where('token_no', 1)->sole();
    expect(rejectionReasonOf(fn () => $this->queue->move($t1, 'up', 'Top already', $this->reception)))->toBe('cannot_move');
});

it('moves to an explicit position and an explicit priority', function () {
    $this->seedFairnessQueue();
    $t5 = Encounter::query()->where('token_no', 5)->sole();

    $this->queue->reorder($t5, 'Medical emergency', $this->reception, position: 1);
    expect(tokenOrder($this->queue, $this->doctor))->toBe([5, 1, 2, 3, 4, 6]);

    $t3 = Encounter::query()->where('token_no', 3)->sole();
    $this->queue->reorder($t3, 'Doctor requested', $this->reception, priority: 100);
    expect(tokenOrder($this->queue, $this->doctor)[0])->toBe(3)
        ->and($t3->fresh()->queue_priority)->toBe(100);
});

it('requires queue.manage and a reason, stores the reason and audits it', function () {
    $this->seedFairnessQueue();
    $t3 = Encounter::query()->where('token_no', 3)->sole();

    expect(fn () => $this->queue->move($t3, 'up', 'Doctor requested', $this->doctor))->toThrow(AuthorizationException::class)
        ->and(rejectionReasonOf(fn () => $this->queue->move($t3, 'up', '   ', $this->reception)))->toBe('reason_required');

    $this->queue->move($t3, 'up', 'Doctor requested', $this->reception);

    $audit = AuditLog::query()->where('action', 'queue.reordered')->sole();
    expect($t3->fresh()->queue_reorder_reason)->toBe('Doctor requested')
        ->and($audit->reason)->toBe('Doctor requested')
        ->and((int) $audit->entity_id)->toBe($t3->id);
});

it('refuses to reorder a patient who is not waiting', function () {
    $consulting = $this->queued(1, '09:00', null, ['status' => EncounterStatus::InConsult]);
    $this->queued(2, '09:10');

    expect(rejectionReasonOf(fn () => $this->queue->reorder($consulting, 'Some reason', $this->reception, position: 2)))->toBe('not_waiting');
});

it('cancels through the state machine with a reason', function () {
    $e = $this->queued(1, '09:20');

    expect(rejectionReasonOf(fn () => $this->queue->cancel($e, '', $this->reception)))->toBe('reason_required')
        ->and(fn () => $this->queue->cancel($e, 'Patient left', $this->doctor))->toThrow(AuthorizationException::class);

    $this->queue->cancel($e, 'Patient left', $this->reception);

    expect($e->fresh()->status)->toBe(EncounterStatus::Cancelled)
        ->and($e->fresh()->cancel_reason)->toBe('Patient left')
        ->and(AuditLog::query()->where('action', 'encounter.cancelled')->count())->toBe(1)
        ->and($this->queue->forDoctor($this->doctor, '2026-12-15'))->toHaveCount(0);
});

function rejectionReasonOf(callable $fn): ?string
{
    try {
        $fn();
    } catch (OpdActionRejected $e) {
        return $e->reason;
    }

    return null;
}
