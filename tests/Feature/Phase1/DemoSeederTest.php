<?php

use App\Enums\AppointmentStatus;
use App\Enums\EncounterStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\DoctorSchedule;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\TokenCounter;
use App\Models\UhidCounter;
use App\Models\User;
use App\Models\Vital;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\Phase1DemoSeeder;
use Database\Seeders\Support\DemoRoster;
use Database\Seeders\Support\DemoStaff;

it('refuses to run when APP_ENV is production', function () {
    app()->detectEnvironment(fn () => 'production');

    // Run the seeder directly: the db:seed path would prompt for confirmation in production.
    expect(fn () => app(Phase1DemoSeeder::class)->run())
        ->toThrow(RuntimeException::class, 'refuses to run when APP_ENV=production');

    expect(Patient::query()->count())->toBe(0);
    expect(User::query()->count())->toBe(0);
});

it('refuses to add demo data when non-demo patients exist, unless forced', function () {
    $real = Patient::factory()->create(['mobile' => '9876543210']);

    expect(fn () => $this->seed(Phase1DemoSeeder::class))
        ->toThrow(RuntimeException::class, 'non-demo patient');
    expect(Patient::query()->count())->toBe(1);

    putenv(Phase1DemoSeeder::FORCE_ENV.'=1');
    try {
        $this->seed(Phase1DemoSeeder::class);
    } finally {
        putenv(Phase1DemoSeeder::FORCE_ENV.'=');
    }

    // The real record is untouched and demo UHIDs continue after it, never reusing a number.
    expect($real->fresh()->uhid)->toBe($real->uhid);
    expect(Patient::query()->whereBetween('mobile', [DemoRoster::MOBILE_MIN, DemoRoster::MOBILE_MAX])->count())->toBe(60);
    expect(Patient::query()->pluck('uhid')->unique())->toHaveCount(61);
});

it('creates the expected counts', function () {
    $this->seed(Phase1DemoSeeder::class);

    expect(Branch::query()->where('code', 'BR1')->count())->toBe(1);
    expect(Patient::query()->count())->toBe(60);
    expect(Patient::query()->where('dob', null)->count())->toBe(2);
    expect(Patient::query()->whereNotNull('guardian_name')->count())->toBe(9);

    $doctors = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'doctor'))->get();
    expect($doctors)->toHaveCount(4);
    expect($doctors->pluck('email')->sort()->values()->all())->toBe(collect(DemoStaff::DOCTOR_EMAILS)->values()->sort()->values()->all());

    expect(DoctorSchedule::query()->count())->toBe(4 * 6 * 2);
    expect(DoctorSchedule::query()->where('weekday', 0)->count())->toBe(0);

    expect(Appointment::query()->count())->toBe(47);
    expect(Appointment::query()->where('status', AppointmentStatus::CheckedIn)->count())->toBe(8);
    expect(Appointment::query()->where('status', AppointmentStatus::Booked)->count())->toBe(37);
    expect(Appointment::query()->where('status', AppointmentStatus::NoShow)->count())->toBe(1);
    expect(Appointment::query()->where('status', AppointmentStatus::Cancelled)->count())->toBe(1);

    expect(Encounter::query()->count())->toBe(10);
    expect(Encounter::query()->whereNull('appointment_id')->count())->toBe(2);
    expect(Encounter::query()->where('status', EncounterStatus::InConsult)->count())->toBe(1);
    expect(TokenCounter::query()->count())->toBe(4);
    expect(Vital::query()->count())->toBe(7);
    expect(Vital::query()->whereNotNull('superseded_by_id')->count())->toBe(1);
});

it('keeps the seeded invariants', function () {
    $this->seed(Phase1DemoSeeder::class);

    $branchId = Branch::query()->where('code', 'BR1')->value('id');

    // Unique tokens per doctor per day, numbered 1..n with no gaps.
    foreach (Encounter::query()->get()->groupBy(fn (Encounter $e) => $e->doctor_id.'|'.$e->token_date->toDateString()) as $group) {
        $tokens = $group->pluck('token_no')->sort()->values()->all();
        expect($tokens)->toBe(range(1, count($tokens)));
    }

    // slot_lock only on active appointments, in the documented format.
    $active = [AppointmentStatus::Booked, AppointmentStatus::CheckedIn, AppointmentStatus::Completed];
    foreach (Appointment::query()->get() as $appointment) {
        if (in_array($appointment->status, $active, true)) {
            expect($appointment->slot_lock)->toBe($appointment->doctor_id.'|'.$appointment->slot_start->utc()->format('Y-m-d H:i:s'));
        } else {
            expect($appointment->slot_lock)->toBeNull();
        }
    }

    // Each encounter from an appointment shares its patient, doctor and branch, and the appointment is checked in.
    foreach (Encounter::query()->whereNotNull('appointment_id')->with('appointment')->get() as $encounter) {
        expect($encounter->appointment->status)->toBe(AppointmentStatus::CheckedIn);
        expect($encounter->patient_id)->toBe($encounter->appointment->patient_id);
        expect($encounter->doctor_id)->toBe($encounter->appointment->doctor_id);
    }

    // Branch ids are consistent across every seeded table.
    expect(Patient::acrossBranches()->where('branch_id', '!=', $branchId)->count())->toBe(0);
    expect(Appointment::acrossBranches()->where('branch_id', '!=', $branchId)->count())->toBe(0);
    expect(Encounter::acrossBranches()->where('branch_id', '!=', $branchId)->count())->toBe(0);
    expect(Vital::acrossBranches()->where('branch_id', '!=', $branchId)->count())->toBe(0);
    expect(UhidCounter::query()->where('branch_id', $branchId)->value('last_number'))->toBe(60);

    // Each encounter's patient belongs to the same branch as the encounter.
    expect(Encounter::acrossBranches()->join('patients', 'patients.id', '=', 'encounters.patient_id')
        ->whereColumn('patients.branch_id', '!=', 'encounters.branch_id')->count())->toBe(0);

    // Every vital row is linked to its encounter's patient.
    foreach (Vital::acrossBranches()->with('encounter')->get() as $vital) {
        expect($vital->patient_id)->toBe($vital->encounter->patient_id);
    }
});

it('uses only fake mobiles and synthetic accounts', function () {
    $this->seed(Phase1DemoSeeder::class);

    $mobiles = Patient::query()->pluck('mobile');
    // 3 spelling pairs and 2 family pairs each reuse one mobile: 60 rows, 55 distinct numbers.
    expect($mobiles->unique())->toHaveCount(55);
    foreach ($mobiles as $mobile) {
        expect($mobile)->toMatch('/^90000\d{5}$/');
        expect(strcmp($mobile, DemoRoster::MOBILE_MIN) >= 0 && strcmp($mobile, DemoRoster::MOBILE_MAX) <= 0)->toBeTrue();
    }

    $emails = User::query()->pluck('email');
    foreach ($emails as $email) {
        expect($email)->toEndWith('.test');
        expect(strtolower($email))->not->toContain('gmail');
    }
});

it('marks deliberate duplicates correctly', function () {
    $this->seed(Phase1DemoSeeder::class);

    $patients = Patient::query()->orderBy('id')->get()->values();

    foreach (DemoRoster::SPELLING_PAIRS as [$a, $b]) {
        $first = $patients[$a];
        $second = $patients[$b];

        expect($first->dob->toDateString())->toBe($second->dob->toDateString());
        expect($first->gender)->toBe($second->gender);
        expect($first->mobile)->toBe($second->mobile);
        expect($first->name_normalized)->not->toBe($second->name_normalized);
    }

    foreach (DemoRoster::FAMILY_PAIRS as [$a, $b]) {
        expect($patients[$a]->mobile)->toBe($patients[$b]->mobile);
        expect($patients[$a]->name)->not->toBe($patients[$b]->name);
    }

    // The duplicate and family rows stay out of today's OPD.
    $queued = Appointment::query()->pluck('patient_id')->merge(Encounter::query()->pluck('patient_id'));
    $pairIndices = array_merge(...array_values(DemoRoster::SPELLING_PAIRS), ...array_values(DemoRoster::FAMILY_PAIRS));
    foreach ($pairIndices as $index) {
        expect($queued->contains($patients[$index]->id))->toBeFalse();
    }
});

it('is idempotent: a second run on the same database adds nothing', function () {
    $this->seed(Phase1DemoSeeder::class);

    $snapshot = fn () => [
        'patients' => Patient::query()->count(),
        'users' => User::query()->count(),
        'schedules' => DoctorSchedule::query()->count(),
        'appointments' => Appointment::query()->count(),
        'encounters' => Encounter::query()->count(),
        'vitals' => Vital::query()->count(),
        'tokens' => TokenCounter::query()->count(),
        'uhid_counter' => UhidCounter::query()->value('last_number'),
    ];

    $before = $snapshot();
    $this->seed(Phase1DemoSeeder::class);

    expect($snapshot())->toBe($before);
    expect(User::query()->where('email', 'doctor@example.test')->count())->toBe(1);
    expect(User::query()->where('email', 'reception@example.test')->count())->toBe(1);
});

it('does not duplicate the staff it reuses from DemoUsersSeeder', function () {
    $this->seed(Phase1DemoSeeder::class);

    expect(User::query()->whereIn('email', array_keys(DemoUsersSeeder::USERS))->count())
        ->toBe(count(DemoUsersSeeder::USERS));
});
