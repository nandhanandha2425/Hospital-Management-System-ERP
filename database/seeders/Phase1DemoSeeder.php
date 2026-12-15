<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Enums\EncounterSource;
use App\Enums\EncounterStatus;
use App\Enums\EncounterType;
use App\Enums\FeeStatus;
use App\Enums\Gender;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\DoctorSchedule;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\TokenCounter;
use App\Models\UhidCounter;
use App\Models\User;
use App\Models\Vital;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\DemoRoster;
use Database\Seeders\Support\DemoStaff;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * SYNTHETIC demo data for Phase 1 (patients, doctor schedules, today's OPD).
 *
 * Refuses to run in production. Does nothing when demo patients already exist,
 * so a second run creates no duplicates. Refuses when non-demo patients exist,
 * unless HMS_DEMO_FORCE=1 is set. Rows are written through the models with
 * explicit branch_id values; the UHID and token services are not called.
 *
 * Run: php artisan db:seed --class=Phase1DemoSeeder
 */
class Phase1DemoSeeder extends Seeder
{
    public const FORCE_ENV = 'HMS_DEMO_FORCE';

    /** Hospital-local windows for each doctor, Monday to Saturday. */
    public const WINDOWS = [['09:00:00', '13:00:00'], ['16:00:00', '19:00:00']];

    public const SLOT_MINUTES = 15;

    /**
     * Today's OPD plan per department. Indices are 15-minute slots counted from
     * the start of the day's windows (0 = 09:00, 16 = 16:00). `checked_in`
     * slots get encounters with tokens 1..n in order, then walk-ins follow.
     * `in_consult_token` marks the one encounter being seen right now.
     *
     * `vitals` maps a token to who recorded it (reception|nurse). `corrected`
     * lists tokens whose reception reading is then corrected by the nurse.
     *
     * @var array<string, array{checked_in: list<int>, no_show: list<int>, cancelled: list<int>, booked: list<int>, walk_ins: int, in_consult_token?: int, vitals: array<int, string>, corrected?: list<int>}>
     */
    public const OPD_PLAN = [
        'General Medicine' => [
            'checked_in' => [0, 1, 2], 'no_show' => [3], 'cancelled' => [],
            'booked' => [5, 7, 9, 11, 13, 15, 17, 19, 21, 23],
            'walk_ins' => 1, 'in_consult_token' => 1,
            'vitals' => [1 => 'nurse', 2 => 'reception', 3 => 'nurse'],
        ],
        'Paediatrics' => [
            'checked_in' => [0, 1], 'no_show' => [], 'cancelled' => [2],
            'booked' => [4, 6, 8, 10, 12, 14, 16, 18, 20],
            'walk_ins' => 0, 'vitals' => [1 => 'reception'], 'corrected' => [1],
        ],
        'Orthopaedics' => [
            'checked_in' => [0], 'no_show' => [], 'cancelled' => [],
            'booked' => [4, 6, 8, 10, 12, 14, 16, 18],
            'walk_ins' => 1, 'vitals' => [1 => 'nurse'],
        ],
        'Gynaecology' => [
            'checked_in' => [0, 1], 'no_show' => [], 'cancelled' => [],
            'booked' => [3, 5, 7, 9, 11, 13, 15, 17, 19, 21],
            'walk_ins' => 0, 'vitals' => [2 => 'reception'],
        ],
    ];

    /** @var array<string, int> Counts reported at the end of the run. */
    private array $counts = [];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Phase1DemoSeeder refuses to run when APP_ENV=production.');
        }

        $demoPatients = $this->demoPatientQuery()->count();
        $realPatients = $this->realPatientQuery()->count();

        if ($demoPatients > 0) {
            $this->command?->info('Demo patients already exist; nothing to do.');

            return;
        }

        if ($realPatients > 0 && env(self::FORCE_ENV) !== '1') {
            throw new RuntimeException(sprintf(
                'Phase1DemoSeeder refuses to run: the patients table already holds %d non-demo patient(s). '
                .'Set %s=1 to add the demo data alongside them.',
                $realPatients,
                self::FORCE_ENV,
            ));
        }

        $this->call([RolesAndPermissionsSeeder::class, BranchSeeder::class]);
        $branch = Branch::query()->where('code', 'BR1')->firstOrFail();

        if (! $this->demoStaffPresent()) {
            $this->call(DemoUsersSeeder::class);
        }

        $receptionist = User::query()->where('email', 'reception@example.test')->firstOrFail();
        $nurse = User::query()->where('email', 'nurse@example.test')->firstOrFail();
        $staff = DemoStaff::ensureDoctors($branch);

        DB::transaction(function () use ($branch, $receptionist, $nurse, $staff) {
            $this->seedSchedules($branch, $staff['doctors']);
            $patients = $this->seedPatients($branch, $receptionist);
            $this->seedOpd($branch, $patients, $staff['doctors'], $receptionist, $nurse);
        });

        foreach ($staff['passwords'] as [$email, $password]) {
            $this->command?->warn("Demo doctor {$email} password (shown once): {$password}");
        }

        $this->command?->info('Phase 1 demo data seeded: '.json_encode($this->counts));
    }

    private function demoPatientQuery()
    {
        return Patient::acrossBranches()->whereBetween('mobile', [DemoRoster::MOBILE_MIN, DemoRoster::MOBILE_MAX]);
    }

    private function realPatientQuery()
    {
        return Patient::acrossBranches()->whereNotBetween('mobile', [DemoRoster::MOBILE_MIN, DemoRoster::MOBILE_MAX]);
    }

    private function demoStaffPresent(): bool
    {
        $emails = array_keys(DemoUsersSeeder::USERS);

        return User::query()->whereIn('email', $emails)->count() === count($emails);
    }

    /** @param array<string, User> $doctors */
    private function seedSchedules(Branch $branch, array $doctors): void
    {
        foreach ($doctors as $doctor) {
            for ($weekday = 1; $weekday <= 6; $weekday++) {
                foreach (self::WINDOWS as [$start, $end]) {
                    DoctorSchedule::query()->firstOrCreate(
                        ['doctor_id' => $doctor->id, 'weekday' => $weekday, 'start_time' => $start],
                        [
                            'branch_id' => $branch->id,
                            'end_time' => $end,
                            'slot_minutes' => self::SLOT_MINUTES,
                            'valid_from' => null,
                            'valid_to' => null,
                            'is_active' => true,
                        ],
                    );
                }
            }
        }

        $this->counts['doctors'] = count($doctors);
        $this->counts['doctor_schedules'] = DoctorSchedule::query()->whereIn('doctor_id', collect($doctors)->pluck('id'))->count();
    }

    /** @return list<Patient> Roster order: index N is UHID BR1-(N+1) on a fresh database. */
    private function seedPatients(Branch $branch, User $receptionist): array
    {
        $existing = Patient::acrossBranches()->where('branch_id', $branch->id)->pluck('uhid');
        $firstNumber = $existing->map(fn (string $uhid) => (int) substr($uhid, strrpos($uhid, '-') + 1))->max() ?? 0;
        $patients = [];

        foreach (DemoRoster::patients() as $index => $row) {
            $normalized = $this->normalize($row['name']);
            $gender = Gender::from($row['gender']);
            $mobile = DemoRoster::mobileFor($index);
            $dob = $row['dob'] ?? null;

            $patients[] = Patient::query()->create([
                'branch_id' => $branch->id,
                'uhid' => sprintf('%s-%06d', $branch->code, $firstNumber + $index + 1),
                'name' => $row['name'],
                'name_normalized' => $normalized,
                'name_phonetic' => $this->phonetic($normalized),
                'dob' => $dob,
                'age_years_approx' => $row['age'] ?? null,
                'gender' => $gender,
                'mobile' => $mobile,
                'guardian_name' => $row['guardian'][0] ?? null,
                'guardian_relation' => $row['guardian'][1] ?? null,
                // Same recipe as the patients service: sha256(branch|name_normalized|dob|gender|mobile).
                'dedup_key' => $dob === null ? null : hash('sha256', implode('|', [
                    $branch->id, $normalized, $dob, $gender->value, $mobile,
                ])),
                'duplicate_of_patient_id' => null,
                'duplicate_override_reason' => null,
                'merged_into_id' => null,
                'created_by' => $receptionist->id,
            ]);
        }

        $counter = UhidCounter::query()->firstOrCreate(['branch_id' => $branch->id], ['last_number' => 0]);
        $counter->update(['last_number' => max($counter->last_number, $firstNumber + count($patients))]);

        $this->counts['patients'] = count($patients);

        return $patients;
    }

    /**
     * @param  list<Patient>  $patients
     * @param  array<string, User>  $doctors
     */
    private function seedOpd(Branch $branch, array $patients, array $doctors, User $receptionist, User $nurse): void
    {
        $day = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $tokenDate = $day->toDateString();
        $slots = $this->slotStarts($day);
        $now = CarbonImmutable::now('UTC');

        // Today's OPD uses roster positions 10 onward so duplicate pairs stay out of the queue.
        $pool = array_slice($patients, 10);
        $cursor = 0;
        $nextPatient = function () use (&$cursor, $pool): Patient {
            return $pool[$cursor++] ?? throw new RuntimeException('Demo patient pool exhausted.');
        };

        $appointmentCounts = ['checked_in' => 0, 'booked' => 0, 'no_show' => 0, 'cancelled' => 0];
        $encounterCount = 0;
        $walkInCount = 0;
        $vitalCount = 0;

        foreach (self::OPD_PLAN as $department => $plan) {
            $doctor = $doctors[$department];
            $tokenNo = 0;
            $encountersByToken = [];

            foreach ($plan['checked_in'] as $slotIndex) {
                $appointment = $this->makeAppointment($branch, $nextPatient(), $doctor, $slots[$slotIndex], AppointmentStatus::CheckedIn, $receptionist);
                $tokenNo++;
                $inConsult = ($plan['in_consult_token'] ?? null) === $tokenNo;

                $encountersByToken[$tokenNo] = $this->makeEncounter($branch, $appointment, $tokenNo, $tokenDate, $now, $receptionist, $inConsult);
                $appointmentCounts['checked_in']++;
            }

            foreach ($plan['booked'] as $slotIndex) {
                $this->makeAppointment($branch, $nextPatient(), $doctor, $slots[$slotIndex], AppointmentStatus::Booked, $receptionist);
                $appointmentCounts['booked']++;
            }

            foreach ($plan['no_show'] as $slotIndex) {
                $this->makeAppointment($branch, $nextPatient(), $doctor, $slots[$slotIndex], AppointmentStatus::NoShow, $receptionist);
                $appointmentCounts['no_show']++;
            }

            foreach ($plan['cancelled'] as $slotIndex) {
                $this->makeAppointment($branch, $nextPatient(), $doctor, $slots[$slotIndex], AppointmentStatus::Cancelled, $receptionist);
                $appointmentCounts['cancelled']++;
            }

            for ($walkIn = 0; $walkIn < $plan['walk_ins']; $walkIn++) {
                $tokenNo++;
                $encountersByToken[$tokenNo] = $this->makeEncounter($branch, null, $tokenNo, $tokenDate, $now, $receptionist, false, $nextPatient(), $doctor);
            }

            $encounterCount += count($encountersByToken);

            TokenCounter::query()->create([
                'branch_id' => $branch->id,
                'doctor_id' => $doctor->id,
                'token_date' => $tokenDate,
                'last_no' => $tokenNo,
            ]);

            foreach ($plan['vitals'] as $token => $recorder) {
                $encounter = $encountersByToken[$token];
                $recordedBy = $recorder === 'nurse' ? $nurse : $receptionist;
                $vitalCount += $this->makeVitals($branch, $encounter, $recordedBy, $token, $nurse, in_array($token, $plan['corrected'] ?? [], true));
            }

            $walkInCount += $plan['walk_ins'];
        }

        $this->counts['appointments'] = array_sum($appointmentCounts);
        $this->counts['appointments_by_status'] = $appointmentCounts;
        $this->counts['encounters'] = $encounterCount;
        $this->counts['walk_in_encounters'] = $walkInCount;
        $this->counts['vitals_rows'] = $vitalCount;
    }

    /**
     * Local windows for the day converted to UTC, 15-minute slots, in index order.
     *
     * @return list<CarbonImmutable>
     */
    private function slotStarts(CarbonImmutable $day): array
    {
        $slots = [];

        foreach (self::WINDOWS as [$from, $to]) {
            $cursor = $day->setTimeFromTimeString($from);
            $end = $day->setTimeFromTimeString($to);

            while ($cursor < $end) {
                $slots[] = $cursor->utc();
                $cursor = $cursor->addMinutes(self::SLOT_MINUTES);
            }
        }

        return $slots;
    }

    private function makeAppointment(Branch $branch, Patient $patient, User $doctor, CarbonImmutable $start, AppointmentStatus $status, User $receptionist): Appointment
    {
        $active = in_array($status, [AppointmentStatus::Booked, AppointmentStatus::CheckedIn, AppointmentStatus::Completed], true);
        $cancelled = $status === AppointmentStatus::Cancelled;

        return Appointment::query()->create([
            'branch_id' => $branch->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'slot_start' => $start,
            'slot_end' => $start->addMinutes(self::SLOT_MINUTES),
            'visit_type' => $patient->id % 3 === 0 ? VisitType::FollowUp : VisitType::New,
            'status' => $status,
            // slot_lock is set only while the appointment is active (see docs/phase1-schema.md).
            'slot_lock' => $active ? $doctor->id.'|'.$start->format('Y-m-d H:i:s') : null,
            'cancelled_at' => $cancelled ? CarbonImmutable::now('UTC') : null,
            'cancelled_by' => $cancelled ? $receptionist->id : null,
            'cancel_reason' => $cancelled ? 'Patient asked to reschedule' : null,
            'notes' => null,
            'created_by' => $receptionist->id,
        ]);
    }

    private function makeEncounter(
        Branch $branch,
        ?Appointment $appointment,
        int $tokenNo,
        string $tokenDate,
        CarbonImmutable $now,
        User $receptionist,
        bool $inConsult,
        ?Patient $walkInPatient = null,
        ?User $walkInDoctor = null,
    ): Encounter {
        $doctorId = $appointment?->doctor_id ?? $walkInDoctor->id;
        $patientId = $appointment?->patient_id ?? $walkInPatient->id;

        return Encounter::query()->create([
            'branch_id' => $branch->id,
            'patient_id' => $patientId,
            'doctor_id' => $doctorId,
            'appointment_id' => $appointment?->id,
            'type' => EncounterType::Opd,
            'source' => $appointment ? EncounterSource::Appointment : EncounterSource::WalkIn,
            'status' => $inConsult ? EncounterStatus::InConsult : EncounterStatus::Waiting,
            'token_date' => $tokenDate,
            'token_no' => $tokenNo,
            'queue_priority' => 0,
            'queue_reorder_reason' => null,
            'checked_in_at' => $now,
            'called_at' => $inConsult ? $now : null,
            'started_at' => $inConsult ? $now : null,
            'completed_at' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'fee_status' => FeeStatus::Pending,
            'checked_in_by' => $receptionist->id,
        ]);
    }

    /**
     * Records a vitals set. For the Paediatrics token 1, the reception entry is
     * then corrected by the nurse: a new row is inserted and the old row is pointed at it.
     */
    private function makeVitals(Branch $branch, Encounter $encounter, User $recordedBy, int $token, User $nurse, bool $withCorrection): int
    {
        $original = $this->vitalValues($token);
        $first = Vital::query()->create($original + [
            'branch_id' => $branch->id,
            'encounter_id' => $encounter->id,
            'patient_id' => $encounter->patient_id,
            'recorded_by' => $recordedBy->id,
            'recorded_at' => CarbonImmutable::now('UTC'),
            'superseded_by_id' => null,
        ]);

        if (! $withCorrection) {
            return 1;
        }

        $correction = Vital::query()->create($this->vitalValues($token, correction: true) + [
            'branch_id' => $branch->id,
            'encounter_id' => $encounter->id,
            'patient_id' => $encounter->patient_id,
            'recorded_by' => $nurse->id,
            'recorded_at' => CarbonImmutable::now('UTC'),
            'superseded_by_id' => null,
        ]);

        $first->update(['superseded_by_id' => $correction->id]);

        return 2;
    }

    /** @return array<string, int|string> */
    private function vitalValues(int $token, bool $correction = false): array
    {
        $bump = $correction ? 2 : 0;

        return [
            'bp_systolic' => 116 + $token * 3 + $bump,
            'bp_diastolic' => 74 + $token + $bump,
            'pulse' => 70 + $token * 2 + $bump,
            'temperature_c' => number_format(36.6 + $token / 10 + ($correction ? 0.2 : 0), 1, '.', ''),
            'weight_kg' => number_format(48.5 + $token * 4.2, 2, '.', ''),
            'height_cm' => number_format(158.0 + $token * 3.5, 1, '.', ''),
            'spo2' => 97 - $token % 2,
        ];
    }

    /** Lowercase and trim, collapsing whitespace. A plain fallback, not a phonetic key. */
    private function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * Phonetic key when a normalizer class exists (checked, not required). Null otherwise.
     */
    private function phonetic(string $normalized): ?string
    {
        $class = 'App\\Services\\Patients\\NameNormalizer';

        if (class_exists($class) && method_exists($class, 'phonetic')) {
            return app($class)->phonetic($normalized);
        }

        return null;
    }
}
