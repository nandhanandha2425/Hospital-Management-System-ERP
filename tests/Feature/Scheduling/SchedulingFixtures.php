<?php

namespace Tests\Feature\Scheduling;

use App\Models\Branch;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;

/**
 * Synthetic fixtures for the scheduling tests. Calendar used throughout
 * (hospital timezone Asia/Kolkata, UTC+05:30, no DST):
 *
 *   NOW      Tue 2026-12-15 09:30 IST = 04:00Z   (travelTo)
 *   DAY      Wed 2026-12-16, weekday 3
 *   09:00 IST on DAY = 2026-12-16T03:30:00Z
 */
final class SchedulingFixtures
{
    public const NOW = '2026-12-15 04:00:00';

    public const DAY = '2026-12-16';

    public const WEEKDAY = 3;

    public static function branch(string $code = 'BR1'): Branch
    {
        return Branch::query()->firstOrCreate(['code' => $code], ['name' => "Branch {$code}", 'is_active' => true]);
    }

    public static function user(string $role, ?Branch $branch = null): User
    {
        return User::factory()->withRoles($role)->inBranch($branch ?? self::branch())->create();
    }

    public static function doctor(?Branch $branch = null): User
    {
        return self::user('doctor', $branch);
    }

    public static function patient(?Branch $branch = null): Patient
    {
        return Patient::factory()->create(['branch_id' => ($branch ?? self::branch())->id]);
    }

    /** Wednesday 09:00-10:00 IST, 15-minute slots, unless overridden. */
    public static function schedule(User $doctor, array $attributes = [], ?Branch $branch = null): DoctorSchedule
    {
        return DoctorSchedule::factory()->create($attributes + [
            'branch_id' => ($branch ?? self::branch())->id,
            'doctor_id' => $doctor->id,
            'weekday' => self::WEEKDAY,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'slot_minutes' => 15,
        ]);
    }

    /** Run fixture setup with nobody logged in (fixtures for other branches), then restore the user. */
    public static function asSystem(callable $callback): mixed
    {
        $user = Auth::user();
        Auth::forgetGuards();

        try {
            return $callback();
        } finally {
            if ($user !== null) {
                Auth::setUser($user);
            }
        }
    }

    /** The UTC instant of a wall-clock time (IST) on DAY, as "Y-m-d\TH:i:s\Z". */
    public static function at(string $time, string $day = self::DAY): string
    {
        return CarbonImmutable::parse("{$day} {$time}:00", 'Asia/Kolkata')->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
