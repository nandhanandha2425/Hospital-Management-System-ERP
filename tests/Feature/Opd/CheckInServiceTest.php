<?php

use App\Enums\AppointmentStatus;
use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\FeeStatus;
use App\Models\AuditLog;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\TokenCounter;
use App\Services\Opd\CheckInService;
use App\Services\Opd\EncounterStateMachine;
use App\Services\Opd\OpdActionRejected;
use App\Services\Rbac\BranchScopeViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Feature\Opd\OpdFixtures;

uses(OpdFixtures::class);

beforeEach(function () {
    $this->setUpOpd();
    $this->actingAs($this->reception);
    $this->service = app(CheckInService::class);
});

function rejectionReason(callable $fn): ?string
{
    try {
        $fn();
    } catch (OpdActionRejected $e) {
        return $e->reason;
    }

    return null;
}

it('checks in a booked appointment: one encounter, one token, appointment checked_in, audited', function () {
    $appointment = $this->appointmentAt('10:15');

    $encounter = $this->service->checkInAppointment($appointment, $this->reception);

    expect(Encounter::query()->count())->toBe(1)
        ->and($encounter->source)->toBe(EncounterSource::Appointment)
        ->and($encounter->status)->toBe(EncounterStatus::Waiting)
        ->and($encounter->fee_status)->toBe(FeeStatus::Pending)
        ->and($encounter->token_no)->toBe(1)
        ->and($encounter->token_date->toDateString())->toBe('2026-12-15')
        ->and($encounter->appointment_id)->toBe($appointment->id)
        ->and($encounter->patient_id)->toBe($appointment->patient_id)
        ->and($encounter->doctor_id)->toBe($this->doctor->id)
        ->and($encounter->branch_id)->toBe($this->branch->id)
        ->and($encounter->checked_in_by)->toBe($this->reception->id)
        ->and($encounter->checked_in_at)->not->toBeNull()
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::CheckedIn)
        ->and(TokenCounter::query()->sole()->last_no)->toBe(1);

    $audit = AuditLog::query()->where('action', 'opd.checked_in')->sole();
    expect((int) $audit->entity_id)->toBe($encounter->id)
        ->and((int) $audit->user_id)->toBe($this->reception->id);
});

it('is idempotent: a second check-in returns the same encounter and never a second token', function () {
    $appointment = $this->appointmentAt('10:15');

    $first = $this->service->checkInAppointment($appointment, $this->reception);
    $second = $this->service->checkInAppointment($appointment->fresh(), $this->reception);
    $stale = $this->service->checkInAppointment($appointment, $this->reception); // stale model still says booked

    expect($second->id)->toBe($first->id)
        ->and($stale->id)->toBe($first->id)
        ->and(Encounter::query()->count())->toBe(1)
        ->and(TokenCounter::query()->sole()->last_no)->toBe(1)
        ->and(AuditLog::query()->where('action', 'opd.checked_in')->count())->toBe(1);
});

it('returns the winner when a racing check-in already created the encounter', function () {
    $appointment = $this->appointmentAt('10:15');
    // The racer committed its encounter, but our copy of the appointment row is still "booked".
    $winner = Encounter::factory()->forAppointment($appointment)->create(['token_no' => 1, 'token_date' => '2026-12-15']);

    $result = $this->service->checkInAppointment($appointment, $this->reception);

    expect($result->id)->toBe($winner->id)->and(Encounter::query()->count())->toBe(1);
});

it('survives a unique-index violation mid-transaction with exactly one encounter and no wasted token', function () {
    $appointment = $this->appointmentAt('10:15');
    $collided = false;
    Encounter::creating(function () use (&$collided) {
        if (! $collided) {
            $collided = true;
            throw new UniqueConstraintViolationException('sqlite', 'insert into "encounters"', [], new PDOException('UNIQUE constraint failed'));
        }
    });

    $encounter = $this->service->checkInAppointment($appointment, $this->reception);

    expect($collided)->toBeTrue()
        ->and(Encounter::query()->count())->toBe(1)
        ->and($encounter->token_no)->toBe(1)
        ->and(TokenCounter::query()->sole()->last_no)->toBe(1)
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::CheckedIn);
});

it('only checks in booked appointments', function () {
    $appointment = $this->appointmentAt('10:15', ['status' => 'cancelled']);

    expect(rejectionReason(fn () => $this->service->checkInAppointment($appointment, $this->reception)))->toBe('appointment_not_booked')
        ->and(Encounter::query()->count())->toBe(0);
});

it('opens check-in 60 minutes before the slot and allows late arrivals the same day', function (string $slot, string $day, ?string $reason) {
    $appointment = $this->appointmentAt($slot, [], $day);

    expect(rejectionReason(fn () => $this->service->checkInAppointment($appointment, $this->reception)))->toBe($reason);
})->with([
    'exactly 60 min early' => ['11:00', '2026-12-15', null],
    '61 min early' => ['11:01', '2026-12-15', 'too_early'],
    'in progress' => ['09:55', '2026-12-15', null],
    'two hours late' => ['08:00', '2026-12-15', null],
    'tomorrow' => ['09:00', '2026-12-16', 'not_today'],
    'yesterday' => ['10:00', '2026-12-14', 'not_today'],
]);

it('honours a configured early window', function () {
    config(['hms.checkin_early_minutes' => 120]);

    $encounter = $this->service->checkInAppointment($this->appointmentAt('11:45'), $this->reception);

    expect($encounter->exists)->toBeTrue();
});

it('rejects a merged patient and points at the survivor', function () {
    $survivor = $this->patient();
    $merged = $this->patient(['merged_into_id' => $survivor->id]);
    $appointment = $this->appointmentAt('10:15', ['patient_id' => $merged->id]);

    try {
        $this->service->checkInAppointment($appointment, $this->reception);
        $this->fail('Expected a rejection');
    } catch (OpdActionRejected $e) {
        expect($e->reason)->toBe('patient_merged')->and($e->survivorPatientId)->toBe($survivor->id);
    }

    expect(rejectionReason(fn () => $this->service->registerWalkIn($merged, $this->doctor, $this->reception)))->toBe('patient_merged')
        ->and(Encounter::query()->count())->toBe(0);
});

it('rejects an appointment whose patient belongs to another branch', function () {
    $foreign = $this->asSystem(fn () => Patient::factory()->create(['branch_id' => $this->otherBranch()->id]));
    $appointment = $this->appointmentAt('10:15', ['patient_id' => $foreign->id]);

    expect(rejectionReason(fn () => $this->service->checkInAppointment($appointment, $this->reception)))->toBe('branch_mismatch')
        ->and(Encounter::query()->count())->toBe(0);
});

it('refuses staff from another branch and staff without appointments.checkin', function () {
    $appointment = $this->appointmentAt('10:15');
    $outsider = $this->staff('receptionist', $this->otherBranch());
    $nurse = $this->staff('nurse');

    expect(fn () => $this->service->checkInAppointment($appointment, $outsider))->toThrow(BranchScopeViolation::class)
        ->and(fn () => $this->service->checkInAppointment($appointment, $nurse))->toThrow(AuthorizationException::class)
        ->and(Encounter::query()->count())->toBe(0);
});

it('registers a walk-in with the next token', function () {
    $this->service->checkInAppointment($this->appointmentAt('10:15'), $this->reception);
    $patient = $this->patient();

    $walkIn = $this->service->registerWalkIn($patient, $this->doctor, $this->reception);

    expect($walkIn->source)->toBe(EncounterSource::WalkIn)
        ->and($walkIn->appointment_id)->toBeNull()
        ->and($walkIn->token_no)->toBe(2)
        ->and($walkIn->status)->toBe(EncounterStatus::Waiting);
});

it('does not queue the same patient twice with the same doctor while active', function () {
    $patient = $this->patient();
    $first = $this->service->registerWalkIn($patient, $this->doctor, $this->reception);

    expect(rejectionReason(fn () => $this->service->registerWalkIn($patient, $this->doctor, $this->reception)))->toBe('already_queued');

    app(EncounterStateMachine::class)->callIn($first, $this->doctor);
    expect(rejectionReason(fn () => $this->service->registerWalkIn($patient, $this->doctor, $this->reception)))->toBe('already_queued');

    // An appointment for the same patient and doctor is refused too while the walk-in is active.
    $appointment = $this->appointmentAt('10:30', ['patient_id' => $patient->id]);
    expect(rejectionReason(fn () => $this->service->checkInAppointment($appointment, $this->reception)))->toBe('already_queued');

    // Another doctor is fine; after completion the same doctor is fine again.
    $other = $this->staff('doctor');
    expect($this->service->registerWalkIn($patient, $other, $this->reception)->token_no)->toBe(1);
    app(EncounterStateMachine::class)->complete($first->fresh(), $this->doctor);
    expect($this->service->registerWalkIn($patient, $this->doctor, $this->reception)->token_no)->toBe(2);
});

it('only queues walk-ins for an active doctor at the patient\'s branch', function () {
    $patient = $this->patient();
    $nurse = $this->staff('nurse');
    $farDoctor = $this->staff('doctor', $this->otherBranch());

    expect(rejectionReason(fn () => $this->service->registerWalkIn($patient, $nurse, $this->reception)))->toBe('not_a_doctor')
        ->and(rejectionReason(fn () => $this->service->registerWalkIn($patient, $farDoctor, $this->reception)))->toBe('not_a_doctor');
});
