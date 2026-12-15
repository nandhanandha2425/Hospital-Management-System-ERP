<?php

namespace Tests\Feature\Opd;

use App\Enums\EncounterSource;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;

/**
 * Shared setup for the OPD tests: hospital time is Asia/Kolkata and "now" is
 * 2026-12-15 10:00 IST (04:30 UTC). Synthetic data only.
 */
trait OpdFixtures
{
    protected Branch $branch;

    protected User $doctor;

    protected User $reception;

    protected function setUpOpd(): void
    {
        config([
            'hms.timezone' => 'Asia/Kolkata',
            'hms.checkin_early_minutes' => 60,
            'hms.queue_grace_minutes' => 15,
            'hms.queue_poll_seconds' => 15,
        ]);
        $this->travelTo($this->ist('10:00'));

        $this->branch = Branch::query()->create(['name' => 'Main', 'code' => 'BR1']);
        $this->doctor = $this->staff('doctor');
        $this->reception = $this->staff('receptionist');
    }

    protected function ist(string $time, string $day = '2026-12-15'): CarbonImmutable
    {
        return CarbonImmutable::parse("{$day} {$time}:00", 'Asia/Kolkata');
    }

    protected function staff(string $role, ?Branch $branch = null): User
    {
        return User::factory()->withRoles($role)->inBranch($branch ?? $this->branch)->create();
    }

    protected function otherBranch(): Branch
    {
        return Branch::query()->firstOrCreate(['code' => 'BR2'], ['name' => 'Second']);
    }

    /**
     * Run as the system (no signed-in user), like a seeder: lets a test create
     * rows in a branch the acting user does not belong to.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    protected function asSystem(callable $fn): mixed
    {
        $user = Auth::user();
        Auth::guard()->forgetUser();

        try {
            return $fn();
        } finally {
            if ($user !== null) {
                Auth::setUser($user);
            }
        }
    }

    /** @param  array<string, mixed>  $attrs */
    protected function patient(array $attrs = []): Patient
    {
        return Patient::factory()->create(['branch_id' => $this->branch->id] + $attrs);
    }

    /** A booked appointment today at a hospital-local time. */
    protected function appointmentAt(string $time, array $attrs = [], string $day = '2026-12-15'): Appointment
    {
        $start = $this->ist($time, $day)->utc();
        $branchId = $attrs['branch_id'] ?? $this->branch->id;

        return Appointment::factory()->create($attrs + [
            'branch_id' => $branchId,
            'doctor_id' => $this->doctor->id,
            'patient_id' => fn () => Patient::factory()->create(['branch_id' => $branchId])->id,
            'slot_start' => $start,
            'slot_end' => $start->addMinutes(15),
        ]);
    }

    /** An encounter already in the queue (bypassing check-in) for ordering tests. */
    protected function queued(int $tokenNo, string $arrived, ?string $slot = null, array $attrs = []): Encounter
    {
        $appointment = $slot === null ? null : $this->appointmentAt($slot, ['status' => 'checked_in']);

        return Encounter::factory()->create($attrs + [
            'branch_id' => $this->branch->id,
            'doctor_id' => $this->doctor->id,
            'patient_id' => $appointment?->patient_id ?? $this->patient()->id,
            'appointment_id' => $appointment?->id,
            'source' => $appointment ? EncounterSource::Appointment : EncounterSource::WalkIn,
            'token_date' => '2026-12-15',
            'token_no' => $tokenNo,
            'checked_in_at' => $this->ist($arrived)->utc(),
            'checked_in_by' => $this->reception->id,
        ]);
    }

    /**
     * Now is 10:00. Grace is 15 minutes.
     *   T1 walk-in arrived 09:20                    key 09:20
     *   T2 appointment 09:30, arrived early 09:25   key 09:30 (slot)
     *   T3 walk-in arrived 09:35                    key 09:35
     *   T4 appointment 09:15, arrived 09:40 (late)  key 09:40 (arrival: beyond grace)
     *   T5 appointment 09:45, arrived 09:50         key 09:45 (slot: within grace)
     *   T6 walk-in arrived 09:42                    key 09:42
     */
    protected function seedFairnessQueue(): void
    {
        $this->queued(1, '09:20');
        $this->queued(2, '09:25', '09:30');
        $this->queued(3, '09:35');
        $this->queued(4, '09:40', '09:15');
        $this->queued(5, '09:50', '09:45');
        $this->queued(6, '09:42');
    }
}
