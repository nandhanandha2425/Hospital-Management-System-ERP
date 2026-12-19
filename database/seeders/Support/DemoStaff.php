<?php

namespace Database\Seeders\Support;

use App\Models\Branch;
use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Synthetic doctors for the OPD demo. `doctor@example.test` comes from
 * DemoUsersSeeder and is reused; the three other departments get their own
 * accounts here. Nothing is duplicated: accounts are matched by email.
 */
final class DemoStaff
{
    /**
     * Department => demo account email. The General Medicine doctor is the one
     * DemoUsersSeeder creates.
     *
     * @var array<string, string>
     */
    public const DOCTOR_EMAILS = [
        'General Medicine' => 'doctor@example.test',
        'Paediatrics' => 'paediatrics.doctor@example.test',
        'Orthopaedics' => 'orthopaedics.doctor@example.test',
        'Gynaecology' => 'gynaecology.doctor@example.test',
    ];

    /**
     * Extra doctor accounts: email => [name, staff_id].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const EXTRA_DOCTORS = [
        'paediatrics.doctor@example.test' => ['Demo Doctor (Paediatrics)', 'DEMO-DOC-PAE'],
        'orthopaedics.doctor@example.test' => ['Demo Doctor (Orthopaedics)', 'DEMO-DOC-ORT'],
        'gynaecology.doctor@example.test' => ['Demo Doctor (Gynaecology)', 'DEMO-DOC-GYN'],
    ];

    /**
     * Creates any missing extra doctors on BR1 and returns them keyed by department.
     * Passwords for newly created accounts are returned once, for the console.
     *
     * @return array{doctors: array<string, User>, passwords: list<array{0: string, 1: string}>}
     */
    public static function ensureDoctors(Branch $branch): array
    {
        $doctors = [];
        $passwords = [];

        foreach (self::DOCTOR_EMAILS as $department => $email) {
            if (isset(self::EXTRA_DOCTORS[$email])) {
                [$name, $staffId] = self::EXTRA_DOCTORS[$email];
                $user = User::query()->firstOrNew(['email' => $email]);

                if (! $user->exists) {
                    $password = Str::password(16, symbols: false);
                    $user->fill(['name' => $name, 'staff_id' => $staffId, 'password' => $password]);
                    $user->is_active = true;
                    $user->email_verified_at = now();
                    $user->save();
                    $passwords[] = [$email, $password];
                }

                $user->syncRoles(['doctor']);
                $user->syncBranches([$branch->id]);
            } else {
                $user = User::query()->where('email', $email)->firstOrFail();
            }

            // Give the demo doctor their department, but never overwrite a specialty an admin set.
            if ($user->department_id === null) {
                $user->department_id = Department::query()->where('name', $department)->value('id');
                $user->save();
            }

            $doctors[$department] = $user;
        }

        return ['doctors' => $doctors, 'passwords' => $passwords];
    }
}
