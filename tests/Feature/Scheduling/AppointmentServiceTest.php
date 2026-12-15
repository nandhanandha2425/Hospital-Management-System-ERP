<?php

use App\Enums\AppointmentStatus;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\DoctorSchedule;
use App\Services\Scheduling\AppointmentService;
use App\Services\Scheduling\SchedulingException;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW, 'UTC'));
    $this->branch = F::branch();
    $this->doctor = F::doctor();
    $this->reception = F::user('receptionist');
    $this->patient = F::patient();
    F::schedule($this->doctor);
    $this->service = app(AppointmentService::class);
    $this->actingAs($this->reception);
});

function bookAt(string $time, ?int $patientId = null, array $overrides = []): Appointment
{
    return app(AppointmentService::class)->book(
        $overrides['actor'] ?? test()->reception,
        $patientId ?? test()->patient->id,
        $overrides['doctor'] ?? test()->doctor->id,
        CarbonImmutable::parse(F::at($time)),
        VisitType::New,
        $overrides['repeat'] ?? false,
    );
}

function auditActions(): array
{
    return AuditLog::query()->orderBy('id')->pluck('action')->all();
}

// ---------------------------------------------------------------- booking

it('books a slot and sets slot_lock = "{doctor_id}|{UTC start}"', function () {
    $appointment = bookAt('09:15');

    expect($appointment->status)->toBe(AppointmentStatus::Booked)
        ->and($appointment->slot_lock)->toBe("{$this->doctor->id}|2026-12-16 03:45:00")
        ->and($appointment->slot_end->format('H:i'))->toBe('04:00')
        ->and($appointment->branch_id)->toBe($this->branch->id)
        ->and($appointment->created_by)->toBe($this->reception->id)
        ->and(AppointmentService::slotLock($this->doctor->id, CarbonImmutable::parse(F::at('09:15'))))->toBe($appointment->slot_lock);
});

it('audits the booking with IDs only (no names, mobile numbers or dates of birth)', function () {
    $appointment = bookAt('09:00');

    $entry = AuditLog::query()->where('action', 'appointment.created')->sole();
    $raw = json_encode($entry->getAttributes());

    expect($entry->entity_id)->toBe((string) $appointment->id)
        ->and($raw)->not->toContain($this->patient->name)
        ->and($raw)->not->toContain($this->patient->mobile)
        ->and($raw)->not->toContain($this->doctor->name)
        ->and($entry->metadata['patient_id'])->toBe($this->patient->id)
        ->and($entry->metadata['doctor_id'])->toBe($this->doctor->id);
});

it('refuses a second booking of the same slot and frees it again after cancel', function () {
    $other = F::patient();
    $first = bookAt('09:15');

    expect(fn () => bookAt('09:15', $other->id))->toThrow(SchedulingException::class);

    try {
        bookAt('09:15', $other->id);
    } catch (SchedulingException $e) {
        expect($e->status)->toBe(409);
    }
    expect(Appointment::query()->count())->toBe(1);

    $this->service->cancel($this->reception, $first, 'Patient called to cancel');

    $second = bookAt('09:15', $other->id);
    expect($second->slot_lock)->toBe($first->fresh()->slot_lock ?? $second->slot_lock)
        ->and($first->fresh()->slot_lock)->toBeNull()
        ->and(Appointment::query()->whereNotNull('slot_lock')->count())->toBe(1);
});

it('turns a lost race on the unique slot_lock index into a friendly conflict', function () {
    $other = F::patient();

    // A competing request commits its row between our checks and our INSERT.
    $raced = false;
    Appointment::creating(function (Appointment $incoming) use (&$raced, $other) {
        if ($raced) {
            return;
        }
        $raced = true;
        DB::table('appointments')->insert([
            'branch_id' => $incoming->branch_id, 'patient_id' => $other->id, 'doctor_id' => $incoming->doctor_id,
            'slot_start' => $incoming->slot_start, 'slot_end' => $incoming->slot_end, 'visit_type' => 'new',
            'status' => 'booked', 'slot_lock' => $incoming->slot_lock, 'created_by' => $this->reception->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    try {
        bookAt('09:00');
        $this->fail('Expected a conflict.');
    } catch (SchedulingException $e) {
        expect($e->status)->toBe(409)->and($e->getMessage())->toContain('slot');
    }

    expect($raced)->toBeTrue()
        ->and(AuditLog::query()->where('action', 'appointment.created')->count())->toBe(0);
});

it('rejects a patient from another branch', function () {
    $other = F::branch('BR2');
    $foreign = F::asSystem(fn () => F::patient($other));

    expect(fn () => bookAt('09:00', $foreign->id))->toThrow(SchedulingException::class, 'not found in your branch');

    // Even when the actor belongs to both branches, the doctor must work in the patient's branch.
    $this->reception->branches()->attach($other);
    $this->actingAs($this->reception->fresh());
    expect(fn () => bookAt('09:00', $foreign->id, ['actor' => $this->reception->fresh()]))->toThrow(SchedulingException::class);
});

it('rejects merged patients', function () {
    $survivor = F::patient();
    $this->patient->forceFill(['merged_into_id' => $survivor->id])->save();

    expect(fn () => bookAt('09:00'))->toThrow(SchedulingException::class, 'merged');
});

it('requires an active user holding the doctor role who works in the branch', function () {
    $nurse = F::user('nurse');
    $inactive = F::doctor();
    $inactive->forceFill(['is_active' => false])->save();
    $elsewhere = F::doctor(F::branch('BR2'));

    foreach ([$nurse, $inactive, $elsewhere] as $notBookable) {
        F::schedule($notBookable);
        expect(fn () => bookAt('09:00', null, ['doctor' => $notBookable->id]))->toThrow(SchedulingException::class, 'doctor');
    }
});

it('requires an active schedule covering the slot', function (string $time) {
    expect(fn () => bookAt($time))->toThrow(SchedulingException::class, 'schedule');
})->with(['before the window' => '08:45', 'after the window' => '10:00', 'off the slot grid' => '09:07']);

it('does not book when the doctor\'s schedule has been deactivated', function () {
    DoctorSchedule::query()->update(['is_active' => false]);

    expect(fn () => bookAt('09:00'))->toThrow(SchedulingException::class, 'schedule');
});

it('does not book past slots', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 03:50:00', 'UTC')); // 09:20 IST on the day

    expect(fn () => bookAt('09:15'))->toThrow(SchedulingException::class, 'past')
        ->and(fn () => bookAt('09:30'))->not->toThrow(SchedulingException::class);
});

it('does not book further ahead than the booking horizon', function () {
    config(['hms.booking_horizon_days' => 0]);

    expect(fn () => bookAt('09:00'))->toThrow(SchedulingException::class, 'ahead');
});

it('blocks a second active appointment with the same doctor on the same day unless allowed', function () {
    bookAt('09:00');

    expect(fn () => bookAt('09:30'))->toThrow(SchedulingException::class, 'already has an appointment');

    $repeat = bookAt('09:30', null, ['repeat' => true]);
    expect($repeat->exists)->toBeTrue();

    $entry = AuditLog::query()->where('action', 'appointment.created')->latest('id')->first();
    expect($entry->metadata['same_day_repeat_override'])->toBeTrue();
});

it('lets a patient book the same day again after cancelling', function () {
    $first = bookAt('09:00');
    $this->service->cancel($this->reception, $first, 'Booked by mistake');

    expect(bookAt('09:30')->exists)->toBeTrue();
});

it('lets the same patient see two different doctors on one day', function () {
    $second = F::doctor();
    F::schedule($second);

    bookAt('09:00');

    expect(bookAt('09:00', null, ['doctor' => $second->id])->exists)->toBeTrue();
});

// ----------------------------------------------------------------- cancel

it('cancels a booked appointment with a reason, frees the slot and audits it', function () {
    $appointment = bookAt('09:00');

    $cancelled = $this->service->cancel($this->reception, $appointment, '  Patient   is travelling  ');

    expect($cancelled->status)->toBe(AppointmentStatus::Cancelled)
        ->and($cancelled->slot_lock)->toBeNull()
        ->and($cancelled->cancel_reason)->toBe('Patient is travelling')
        ->and($cancelled->cancelled_by)->toBe($this->reception->id)
        ->and($cancelled->cancelled_at)->not->toBeNull();

    $entry = AuditLog::query()->where('action', 'appointment.cancelled')->sole();
    expect($entry->reason)->toBe('Patient is travelling')
        ->and($entry->entity_id)->toBe((string) $appointment->id)
        ->and(json_encode($entry->getAttributes()))->not->toContain($this->patient->name);
});

it('requires a reason to cancel', function () {
    $appointment = bookAt('09:00');

    expect(fn () => $this->service->cancel($this->reception, $appointment, '   '))->toThrow(SchedulingException::class, 'reason');
    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Booked);
});

it('cancels only booked appointments', function (AppointmentStatus $status) {
    $appointment = Appointment::factory()->create([
        'patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'status' => $status,
        'slot_start' => CarbonImmutable::parse(F::at('09:00')), 'slot_end' => CarbonImmutable::parse(F::at('09:15')),
    ]);

    expect(fn () => $this->service->cancel($this->reception, $appointment, 'Changed my mind'))
        ->toThrow(SchedulingException::class, 'Only booked');
})->with([AppointmentStatus::CheckedIn, AppointmentStatus::Cancelled, AppointmentStatus::NoShow, AppointmentStatus::Completed]);

it('refuses to cancel an appointment of a branch the actor is not in', function () {
    $appointment = bookAt('09:00');
    $outsider = F::user('receptionist', F::branch('BR2'));

    expect(fn () => $this->service->cancel($outsider, $appointment, 'Not mine'))->toThrow(AuthorizationException::class);
});

// ------------------------------------------------------------- reschedule

it('reschedules atomically: old row cancelled as history, new row booked, both audited', function () {
    $old = bookAt('09:00');

    $new = $this->service->reschedule($this->reception, $old, CarbonImmutable::parse(F::at('09:45')), null, 'Doctor is late');

    expect($new->id)->not->toBe($old->id)
        ->and($new->patient_id)->toBe($old->patient_id)
        ->and($new->status)->toBe(AppointmentStatus::Booked)
        ->and($new->slot_lock)->toBe("{$this->doctor->id}|2026-12-16 04:15:00")
        ->and($old->fresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and($old->fresh()->slot_lock)->toBeNull()
        ->and($old->fresh()->cancel_reason)->toBe('Doctor is late');

    expect(auditActions())->toContain('appointment.cancelled', 'appointment.rescheduled');
    $entry = AuditLog::query()->where('action', 'appointment.rescheduled')->sole();
    expect($entry->entity_id)->toBe((string) $new->id)
        ->and($entry->metadata['from_appointment_id'])->toBe($old->id)
        ->and(json_encode($entry->getAttributes()))->not->toContain($this->patient->name);
});

it('keeps the original appointment intact when the new slot is unavailable', function () {
    $old = bookAt('09:00');
    bookAt('09:15', F::patient()->id);
    $auditCount = AuditLog::query()->count();

    expect(fn () => $this->service->reschedule($this->reception, $old, CarbonImmutable::parse(F::at('09:15')), null, 'Doctor is late'))
        ->toThrow(SchedulingException::class);

    expect($old->fresh()->status)->toBe(AppointmentStatus::Booked)
        ->and($old->fresh()->slot_lock)->not->toBeNull()
        ->and(Appointment::query()->count())->toBe(2)
        ->and(AuditLog::query()->count())->toBe($auditCount);
});

it('can move an appointment to another doctor and to a later slot of the same day with the same doctor', function () {
    $second = F::doctor();
    F::schedule($second);
    $old = bookAt('09:00');

    $moved = $this->service->reschedule($this->reception, $old, CarbonImmutable::parse(F::at('09:30')), $second->id, 'Specialist needed');
    expect($moved->doctor_id)->toBe($second->id);

    $again = $this->service->reschedule($this->reception, $moved, CarbonImmutable::parse(F::at('09:45')), null, 'Prefers later');
    expect($again->doctor_id)->toBe($second->id)->and($again->status)->toBe(AppointmentStatus::Booked);
});

it('refuses to reschedule to the same slot, to the past, or without a reason', function () {
    $old = bookAt('09:00');

    expect(fn () => $this->service->reschedule($this->reception, $old, CarbonImmutable::parse(F::at('09:00')), null, 'Why not'))
        ->toThrow(SchedulingException::class, 'different time')
        ->and(fn () => $this->service->reschedule($this->reception, $old, CarbonImmutable::parse(F::at('09:30')), null, ' '))
        ->toThrow(SchedulingException::class, 'reason')
        ->and(fn () => $this->service->reschedule($this->reception, $old, CarbonImmutable::parse('2026-12-14 04:00:00'), null, 'Earlier'))
        ->toThrow(SchedulingException::class);

    expect($old->fresh()->status)->toBe(AppointmentStatus::Booked);
});

it('does not reschedule a checked-in appointment', function () {
    $old = bookAt('09:00');
    $old->forceFill(['status' => AppointmentStatus::CheckedIn])->save();

    expect(fn () => $this->service->reschedule($this->reception, $old, CarbonImmutable::parse(F::at('09:30')), null, 'Too late'))
        ->toThrow(SchedulingException::class, 'Only booked');
});

// ---------------------------------------------------------------- no-show

it('marks no-show only after slot end plus the grace period, and frees the lock', function () {
    expect(config('hms.no_show_grace_minutes'))->toBe(30);
    $appointment = bookAt('09:00'); // ends 09:15 IST = 03:45Z; grace until 04:15Z

    $this->travelTo(CarbonImmutable::parse('2026-12-16 04:14:00', 'UTC'));
    expect(fn () => $this->service->markNoShow($appointment, $this->reception))->toThrow(SchedulingException::class, '30 minutes');
    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Booked);

    $this->travelTo(CarbonImmutable::parse('2026-12-16 04:15:00', 'UTC'));
    $marked = $this->service->markNoShow($appointment, $this->reception);

    expect($marked->status)->toBe(AppointmentStatus::NoShow)
        ->and($marked->slot_lock)->toBeNull();

    $entry = AuditLog::query()->where('action', 'appointment.no_show')->sole();
    expect($entry->user_id)->toBe($this->reception->id)
        ->and($entry->metadata['automatic'])->toBeFalse();
});

it('uses the configured grace period', function () {
    config(['hms.no_show_grace_minutes' => 0]);
    $appointment = bookAt('09:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 03:45:00', 'UTC'));

    expect($this->service->markNoShow($appointment)->status)->toBe(AppointmentStatus::NoShow);
});

it('marks no-show only on booked appointments', function () {
    $appointment = bookAt('09:00');
    $appointment->forceFill(['status' => AppointmentStatus::CheckedIn])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 04:00:00', 'UTC'));

    expect(fn () => $this->service->markNoShow($appointment))->toThrow(SchedulingException::class, 'Only booked');
});

it('knows when a booked appointment is overdue', function () {
    $appointment = bookAt('09:00');

    expect(AppointmentService::isOverdue($appointment, CarbonImmutable::parse('2026-12-16 04:14:00', 'UTC')))->toBeFalse()
        ->and(AppointmentService::isOverdue($appointment, CarbonImmutable::parse('2026-12-16 04:15:00', 'UTC')))->toBeTrue();
});
