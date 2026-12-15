<?php

use App\Models\Appointment;
use App\Services\Scheduling\Slot;
use App\Services\Scheduling\SlotGenerator;
use Carbon\CarbonImmutable;
use Tests\Feature\Scheduling\SchedulingFixtures as F;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse(F::NOW, 'UTC'));
    $this->doctor = F::doctor();
    $this->generator = app(SlotGenerator::class);
});

function slotStarts($slots): array
{
    return $slots->map(fn (Slot $s) => $s->start->format('Y-m-d\TH:i:s\Z'))->all();
}

it('builds 15-minute slots in the hospital timezone and returns them as UTC', function () {
    F::schedule($this->doctor);

    $slots = $this->generator->forDoctorOnDate($this->doctor->id, F::DAY);

    expect(slotStarts($slots))->toBe([F::at('09:00'), F::at('09:15'), F::at('09:30'), F::at('09:45')])
        ->and($slots->first()->start->format('Y-m-d\TH:i:s\Z'))->toBe('2026-12-16T03:30:00Z')
        ->and($slots->first()->end->format('H:i'))->toBe('03:45')
        ->and($slots->every(fn (Slot $s) => $s->status === Slot::FREE))->toBeTrue();
});

it('reads the hospital timezone from config, defaulting to Asia/Kolkata', function () {
    expect(config('hms.hospital_timezone'))->toBe('Asia/Kolkata');

    F::schedule($this->doctor);
    config(['hms.hospital_timezone' => 'UTC']);

    expect(slotStarts($this->generator->forDoctorOnDate($this->doctor->id, F::DAY))[0])->toBe('2026-12-16T09:00:00Z');
});

it('supports split sessions and other slot lengths', function () {
    F::schedule($this->doctor, ['start_time' => '09:00:00', 'end_time' => '10:00:00', 'slot_minutes' => 20]);
    F::schedule($this->doctor, ['start_time' => '16:00:00', 'end_time' => '17:00:00', 'slot_minutes' => 30]);

    expect(slotStarts($this->generator->forDoctorOnDate($this->doctor->id, F::DAY)))
        ->toBe([F::at('09:00'), F::at('09:20'), F::at('09:40'), F::at('16:00'), F::at('16:30')]);
});

it('only emits slots that fit completely inside the window', function () {
    F::schedule($this->doctor, ['end_time' => '09:50:00']);

    expect(slotStarts($this->generator->forDoctorOnDate($this->doctor->id, F::DAY)))
        ->toBe([F::at('09:00'), F::at('09:15'), F::at('09:30')]);
});

it('ignores inactive schedules and other weekdays', function () {
    F::schedule($this->doctor, ['is_active' => false]);
    F::schedule($this->doctor, ['weekday' => 4]);

    expect($this->generator->forDoctorOnDate($this->doctor->id, F::DAY))->toBeEmpty()
        ->and($this->generator->forDoctorOnDate($this->doctor->id, '2026-12-17'))->not->toBeEmpty();
});

it('respects valid_from and valid_to, both inclusive', function (?string $from, ?string $to, bool $expected) {
    F::schedule($this->doctor, ['valid_from' => $from, 'valid_to' => $to]);

    expect($this->generator->forDoctorOnDate($this->doctor->id, F::DAY)->isNotEmpty())->toBe($expected);
})->with([
    'open ended' => [null, null, true],
    'starts on the day' => ['2026-12-16', null, true],
    'starts the next day' => ['2026-12-17', null, false],
    'ends on the day' => [null, '2026-12-16', true],
    'ended the day before' => [null, '2026-12-15', false],
    'inside window' => ['2026-12-10', '2026-12-31', true],
]);

it('marks slots with an active appointment as taken and frees cancelled ones', function () {
    F::schedule($this->doctor);
    $patient = F::patient();

    Appointment::factory()->create([
        'patient_id' => $patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => CarbonImmutable::parse(F::at('09:15')), 'slot_end' => CarbonImmutable::parse(F::at('09:30')),
    ]);
    Appointment::factory()->cancelled()->create([
        'patient_id' => $patient->id, 'doctor_id' => $this->doctor->id,
        'slot_start' => CarbonImmutable::parse(F::at('09:30')), 'slot_end' => CarbonImmutable::parse(F::at('09:45')),
    ]);

    $status = $this->generator->forDoctorOnDate($this->doctor->id, F::DAY)->mapWithKeys(fn (Slot $s) => [$s->start->setTimezone('Asia/Kolkata')->format('H:i') => $s->status]);

    expect($status->all())->toBe(['09:00' => 'free', '09:15' => 'taken', '09:30' => 'free', '09:45' => 'free']);
});

it('does not offer past slots, and a slot that already started is past', function () {
    F::schedule($this->doctor, ['weekday' => 2]); // Tuesday = today (NOW is 09:30 IST)

    $this->travelTo(CarbonImmutable::parse('2026-12-15 03:50:00', 'UTC')); // 09:20 IST

    $status = $this->generator->forDoctorOnDate($this->doctor->id, '2026-12-15')
        ->mapWithKeys(fn (Slot $s) => [$s->start->setTimezone('Asia/Kolkata')->format('H:i') => $s->status]);

    expect($status->all())->toBe(['09:00' => 'past', '09:15' => 'past', '09:30' => 'free', '09:45' => 'free']);
});

it('scopes slots to a branch when asked', function () {
    $other = F::branch('BR2');
    F::schedule($this->doctor);

    expect($this->generator->forDoctorOnDate($this->doctor->id, F::DAY, $other->id))->toBeEmpty()
        ->and($this->generator->forDoctorOnDate($this->doctor->id, F::DAY, F::branch()->id))->toHaveCount(4);
});

it('finds a slot by its exact start', function () {
    F::schedule($this->doctor);

    expect($this->generator->find($this->doctor->id, CarbonImmutable::parse(F::at('09:30'))))->not->toBeNull()
        ->and($this->generator->find($this->doctor->id, CarbonImmutable::parse(F::at('09:07'))))->toBeNull()
        ->and($this->generator->find($this->doctor->id, CarbonImmutable::parse(F::at('10:00'))))->toBeNull();
});
