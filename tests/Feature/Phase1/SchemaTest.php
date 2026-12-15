<?php

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\FeeStatus;
use App\Enums\Gender;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Consultation;
use App\Models\ConsultationAddendum;
use App\Models\DoctorSchedule;
use App\Models\Encounter;
use App\Models\Exceptions\ImmutableRecordException;
use App\Models\Patient;
use App\Models\TokenCounter;
use App\Models\UhidCounter;
use App\Models\User;
use App\Models\Vital;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('creates every Phase 1 table with its key columns', function () {
    $expected = [
        'patients' => ['uhid', 'name_normalized', 'name_phonetic', 'dedup_key', 'duplicate_of_patient_id', 'merged_into_id', 'created_by'],
        'uhid_counters' => ['branch_id', 'last_number'],
        'doctor_schedules' => ['doctor_id', 'weekday', 'slot_minutes', 'valid_from', 'is_active'],
        'appointments' => ['slot_lock', 'slot_start', 'cancelled_by', 'status'],
        'encounters' => ['appointment_id', 'token_date', 'token_no', 'queue_priority', 'fee_status', 'checked_in_by'],
        'token_counters' => ['branch_id', 'doctor_id', 'token_date', 'last_no'],
        'vitals' => ['encounter_id', 'superseded_by_id', 'temperature_c', 'spo2'],
        'consultations' => ['encounter_id', 'status', 'signed_at', 'signed_by'],
        'consultation_addenda' => ['consultation_id', 'author_id', 'body', 'created_at'],
    ];

    foreach ($expected as $table => $columns) {
        expect(Schema::hasTable($table))->toBeTrue("missing table {$table}")
            ->and(Schema::hasColumns($table, $columns))->toBeTrue("missing columns on {$table}");
        // Every domain table is branch-owned.
        expect(Schema::hasColumn($table, 'branch_id'))->toBeTrue("{$table} lacks branch_id");
    }

    expect(Schema::hasColumn('consultation_addenda', 'updated_at'))->toBeFalse();
});

describe('unique constraints', function () {
    it('enforces a unique UHID', function () {
        Patient::factory()->create(['uhid' => 'BR1-000123']);

        expect(fn () => Patient::factory()->create(['uhid' => 'BR1-000123']))->toThrow(QueryException::class);
    });

    it('enforces a unique dedup_key but allows many NULLs', function () {
        $key = str_repeat('a', 64);
        Patient::factory()->create(['dedup_key' => $key]);

        expect(fn () => Patient::factory()->create(['dedup_key' => $key]))->toThrow(QueryException::class);

        Patient::factory()->approximateAge()->count(3)->create(['dedup_key' => null]);
        expect(Patient::query()->whereNull('dedup_key')->count())->toBe(3);
    });

    it('enforces one UHID counter per branch', function () {
        $branch = Branch::query()->create(['name' => 'Main', 'code' => 'BR1']);
        UhidCounter::factory()->create(['branch_id' => $branch->id]);

        expect(fn () => UhidCounter::factory()->create(['branch_id' => $branch->id]))->toThrow(QueryException::class);
    });

    it('enforces a unique slot_lock but allows many NULLs', function () {
        $appointment = Appointment::factory()->create();

        expect(fn () => Appointment::factory()->create(['slot_lock' => $appointment->slot_lock]))
            ->toThrow(QueryException::class);

        Appointment::factory()->cancelled()->count(2)->create();
        expect(Appointment::query()->whereNull('slot_lock')->count())->toBe(2);
    });

    it('enforces a unique (doctor, token_date, token_no)', function () {
        $encounter = Encounter::factory()->create(['token_no' => 7]);

        expect(fn () => Encounter::factory()->create([
            'branch_id' => $encounter->branch_id,
            'doctor_id' => $encounter->doctor_id,
            'token_date' => $encounter->token_date->toDateString(),
            'token_no' => 7,
        ]))->toThrow(QueryException::class);

        // Same token on another day or for another doctor is fine.
        Encounter::factory()->create(['doctor_id' => $encounter->doctor_id, 'token_date' => $encounter->token_date->addDay()->toDateString(), 'token_no' => 7]);
        Encounter::factory()->create(['token_no' => 7]);
        expect(Encounter::query()->count())->toBe(3);
    });

    it('allows one encounter per appointment', function () {
        $appointment = Appointment::factory()->create();
        Encounter::factory()->forAppointment($appointment)->create();

        expect(fn () => Encounter::factory()->forAppointment($appointment)->create())->toThrow(QueryException::class);

        Encounter::factory()->count(2)->create(); // walk-ins: appointment_id NULL never collides
        expect(Encounter::query()->whereNull('appointment_id')->count())->toBe(2);
    });

    it('enforces one token counter per doctor per day', function () {
        $counter = TokenCounter::factory()->create();

        expect(fn () => TokenCounter::factory()->create([
            'branch_id' => $counter->branch_id,
            'doctor_id' => $counter->doctor_id,
            'token_date' => $counter->token_date->toDateString(),
        ]))->toThrow(QueryException::class);
    });

    it('enforces one consultation per encounter', function () {
        $consultation = Consultation::factory()->create();

        expect(fn () => Consultation::factory()->create([
            'branch_id' => $consultation->branch_id,
            'encounter_id' => $consultation->encounter_id,
        ]))->toThrow(QueryException::class);
    });
});

it('restricts deleting rows that clinical data points at', function () {
    $consultation = Consultation::factory()->create();

    expect(fn () => DB::table('encounters')->where('id', $consultation->encounter_id)->delete())
        ->toThrow(QueryException::class);
    expect(fn () => DB::table('users')->where('id', $consultation->doctor_id)->delete())
        ->toThrow(QueryException::class);
});

describe('factories', function () {
    it('produce valid rows for every model', function (string $model) {
        $row = $model::factory()->create();

        expect($row->exists)->toBeTrue()
            ->and($model::acrossBranches()->count())->toBe(1);
    })->with([
        Patient::class,
        DoctorSchedule::class,
        Appointment::class,
        Encounter::class,
        Vital::class,
        Consultation::class,
        ConsultationAddendum::class,
    ]);

    it('produce valid counter rows', function () {
        expect(UhidCounter::factory()->create()->last_number)->toBe(0)
            ->and(TokenCounter::factory()->create()->last_no)->toBe(0);
    });

    it('produce obviously synthetic patient data', function () {
        $patient = Patient::factory()->create();

        expect($patient->uhid)->toMatch('/^BR1-\d{6}$/')
            ->and($patient->mobile)->toMatch('/^90000\d{5}$/')
            ->and($patient->dedup_key)->toHaveLength(64)
            ->and($patient->gender)->toBeInstanceOf(Gender::class);
    });

    it('set slot_lock only for active appointments', function () {
        $booked = Appointment::factory()->create();
        $cancelled = Appointment::factory()->cancelled()->create();

        expect($booked->slot_lock)->toBe($booked->doctor_id.'|'.$booked->slot_start->format('Y-m-d H:i:s'))
            ->and($cancelled->slot_lock)->toBeNull()
            ->and($cancelled->status)->toBe(AppointmentStatus::Cancelled)
            ->and($cancelled->cancelled_by)->not->toBeNull();
    });

    it('allow a patient with only an approximate age', function () {
        $patient = Patient::factory()->approximateAge(42)->create();

        expect($patient->dob)->toBeNull()
            ->and($patient->age_years_approx)->toBe(42)
            ->and($patient->dedup_key)->toBeNull();
    });
});

describe('casts', function () {
    it('casts enums', function () {
        $encounter = Encounter::factory()->create();
        $appointment = Appointment::factory()->followUp()->create();

        expect($encounter->status)->toBe(EncounterStatus::Waiting)
            ->and($encounter->source)->toBe(EncounterSource::WalkIn)
            ->and($encounter->fee_status)->toBe(FeeStatus::Pending)
            ->and($appointment->visit_type)->toBe(VisitType::FollowUp)
            ->and(Consultation::factory()->create()->status)->toBe(ConsultationStatus::Draft);
    });

    it('encrypts abha_id and notes at rest and hides abha_id and dedup_key from serialisation', function () {
        $patient = Patient::factory()->create(['abha_id' => '91-0000-0000-0001']);
        $appointment = Appointment::factory()->create(['notes' => 'Needs wheelchair']);
        $consultation = Consultation::factory()->create(['notes' => 'Synthetic clinical note']);

        expect(DB::table('patients')->value('abha_id'))->not->toContain('0000-0000')
            ->and(DB::table('appointments')->value('notes'))->not->toContain('wheelchair')
            ->and(DB::table('consultations')->value('notes'))->not->toContain('clinical')
            ->and($patient->fresh()->abha_id)->toBe('91-0000-0000-0001')
            ->and($appointment->fresh()->notes)->toBe('Needs wheelchair')
            ->and($consultation->fresh()->notes)->toBe('Synthetic clinical note')
            ->and($patient->toArray())->not->toHaveKeys(['abha_id', 'dedup_key']);
    });

    it('keeps vital decimals at fixed scale', function () {
        $vital = Vital::factory()->create(['temperature_c' => 37, 'weight_kg' => 60.5, 'height_cm' => 170]);

        expect($vital->fresh()->temperature_c)->toBe('37.0')
            ->and($vital->fresh()->weight_kg)->toBe('60.50')
            ->and($vital->fresh()->height_cm)->toBe('170.0');
    });
});

describe('signed consultations and addenda', function () {
    it('lets a draft consultation be edited and signed', function () {
        $consultation = Consultation::factory()->create();

        $consultation->update(['diagnosis' => 'Revised synthetic diagnosis']);
        $consultation->update(['status' => ConsultationStatus::Signed, 'signed_by' => $consultation->doctor_id]);

        expect($consultation->fresh()->isSigned())->toBeTrue()
            ->and($consultation->fresh()->signed_at)->not->toBeNull();
    });

    it('rejects any change to a signed consultation', function (array $change) {
        $consultation = Consultation::factory()->signed()->create();

        expect(fn () => $consultation->update($change))->toThrow(ImmutableRecordException::class);
        expect($consultation->fresh()->diagnosis)->toBe('Synthetic test diagnosis')
            ->and($consultation->fresh()->status)->toBe(ConsultationStatus::Signed);
    })->with([
        'diagnosis' => [['diagnosis' => 'Changed']],
        'notes' => [['notes' => 'Changed']],
        'chief complaint' => [['chief_complaint' => 'Changed']],
        'reopen as draft' => [['status' => ConsultationStatus::Draft]],
    ]);

    it('rejects deleting a signed consultation', function () {
        $consultation = Consultation::factory()->signed()->create();

        expect(fn () => $consultation->delete())->toThrow(ImmutableRecordException::class);
        expect(Consultation::acrossBranches()->count())->toBe(1);
    });

    it('accepts addenda on a signed consultation', function () {
        $consultation = Consultation::factory()->signed()->create();

        ConsultationAddendum::factory()->count(2)->create([
            'branch_id' => $consultation->branch_id,
            'consultation_id' => $consultation->id,
            'author_id' => $consultation->doctor_id,
        ]);

        expect($consultation->addenda()->count())->toBe(2)
            ->and($consultation->fresh()->isSigned())->toBeTrue();
    });

    it('makes addenda append-only', function () {
        $addendum = ConsultationAddendum::factory()->create();

        expect(fn () => $addendum->update(['body' => 'Rewritten']))->toThrow(ImmutableRecordException::class);
        expect(fn () => $addendum->delete())->toThrow(ImmutableRecordException::class);
        expect($addendum->fresh()->body)->toBe('Synthetic test addendum. Not real patient data.')
            ->and($addendum->created_at)->not->toBeNull();
    });
});

describe('relationships', function () {
    it('resolve in both directions', function () {
        $appointment = Appointment::factory()->create();
        $encounter = Encounter::factory()->forAppointment($appointment)->create();
        $vital = Vital::factory()->create(['branch_id' => $encounter->branch_id, 'encounter_id' => $encounter->id]);
        $consultation = Consultation::factory()->signed()->create(['branch_id' => $encounter->branch_id, 'encounter_id' => $encounter->id]);
        $addendum = ConsultationAddendum::factory()->create(['branch_id' => $encounter->branch_id, 'consultation_id' => $consultation->id]);
        $patient = $appointment->patient;

        expect($patient->appointments->pluck('id')->all())->toBe([$appointment->id])
            ->and($patient->encounters->pluck('id')->all())->toBe([$encounter->id])
            ->and($patient->vitals->pluck('id')->all())->toBe([$vital->id])
            ->and($appointment->encounter->is($encounter))->toBeTrue()
            ->and($appointment->doctor)->toBeInstanceOf(User::class)
            ->and($appointment->creator)->toBeInstanceOf(User::class)
            ->and($encounter->patient->is($patient))->toBeTrue()
            ->and($encounter->doctor->is($appointment->doctor))->toBeTrue()
            ->and($encounter->appointment->is($appointment))->toBeTrue()
            ->and($encounter->checkedInBy)->toBeInstanceOf(User::class)
            ->and($encounter->consultation->is($consultation))->toBeTrue()
            ->and($encounter->vitals->pluck('id')->all())->toBe([$vital->id])
            ->and($vital->encounter->is($encounter))->toBeTrue()
            ->and($vital->patient->is($patient))->toBeTrue()
            ->and($vital->recorder)->toBeInstanceOf(User::class)
            ->and($consultation->encounter->is($encounter))->toBeTrue()
            ->and($consultation->signer)->toBeInstanceOf(User::class)
            ->and($consultation->addenda->pluck('id')->all())->toBe([$addendum->id])
            ->and($addendum->consultation->is($consultation))->toBeTrue()
            ->and($addendum->author)->toBeInstanceOf(User::class)
            ->and($patient->branch)->toBeInstanceOf(Branch::class);
    });

    it('link duplicate and merged patients', function () {
        $original = Patient::factory()->create();
        $duplicate = Patient::factory()->create(['duplicate_of_patient_id' => $original->id, 'dedup_key' => null, 'duplicate_override_reason' => 'Twin sibling']);
        $merged = Patient::factory()->create(['merged_into_id' => $original->id]);

        expect($duplicate->duplicateOf->is($original))->toBeTrue()
            ->and($original->duplicates->pluck('id')->all())->toBe([$duplicate->id])
            ->and($merged->mergedInto->is($original))->toBeTrue()
            ->and($original->mergedFrom->pluck('id')->all())->toBe([$merged->id]);
    });

    it('link a correction to the vitals row it supersedes', function () {
        $old = Vital::factory()->create();
        $new = Vital::factory()->create(['branch_id' => $old->branch_id, 'encounter_id' => $old->encounter_id]);
        $old->update(['superseded_by_id' => $new->id]);

        expect($old->supersededBy->is($new))->toBeTrue()
            ->and($new->supersedes->is($old))->toBeTrue();
    });

    it('resolve schedule, counter and cancellation relations', function () {
        $schedule = DoctorSchedule::factory()->create();
        $counter = TokenCounter::factory()->create();
        $uhid = UhidCounter::factory()->create();
        $cancelled = Appointment::factory()->cancelled()->create();

        expect($schedule->doctor)->toBeInstanceOf(User::class)
            ->and($counter->doctor)->toBeInstanceOf(User::class)
            ->and($counter->branch)->toBeInstanceOf(Branch::class)
            ->and($uhid->branch)->toBeInstanceOf(Branch::class)
            ->and($cancelled->canceller)->toBeInstanceOf(User::class);
    });
});

describe('branch scope', function () {
    it('applies to every branch-scoped model', function (string $model) {
        $branchA = Branch::query()->create(['name' => 'Branch A', 'code' => 'BRA']);
        $branchB = Branch::query()->create(['name' => 'Branch B', 'code' => 'BRB']);

        $inA = $model::factory()->create(['branch_id' => $branchA->id]);
        $inB = $model::factory()->create(['branch_id' => $branchB->id]);

        $userA = User::factory()->withRoles('doctor')->inBranch($branchA)->create();
        $this->actingAs($userA);

        expect($model::query()->pluck('id')->all())->toBe([$inA->id])
            ->and($model::query()->find($inB->id))->toBeNull()
            ->and($model::acrossBranches()->count())->toBe(2);
    })->with([
        Patient::class,
        DoctorSchedule::class,
        Appointment::class,
        Encounter::class,
        Vital::class,
        Consultation::class,
        ConsultationAddendum::class,
    ]);
});
