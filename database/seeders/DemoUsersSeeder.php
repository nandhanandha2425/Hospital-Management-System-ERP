<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic staff accounts for local/demo use: one per role plus a senior lab
 * technician. Passwords are random on every run and printed once to the
 * console; they are never stored in plain text or logged.
 */
class DemoUsersSeeder extends Seeder
{
    /** @var array<string, array{name: string, staff_id: string, roles: list<string>}> */
    public const USERS = [
        'reception@example.test' => ['name' => 'Demo Receptionist', 'staff_id' => 'DEMO-REC', 'roles' => ['receptionist']],
        'doctor@example.test' => ['name' => 'Demo Doctor', 'staff_id' => 'DEMO-DOC', 'roles' => ['doctor']],
        'nurse@example.test' => ['name' => 'Demo Nurse', 'staff_id' => 'DEMO-NUR', 'roles' => ['nurse']],
        'lab@example.test' => ['name' => 'Demo Lab Technician', 'staff_id' => 'DEMO-LAB', 'roles' => ['lab_technician']],
        'senior.lab@example.test' => ['name' => 'Demo Senior Lab Technician', 'staff_id' => 'DEMO-SLAB', 'roles' => ['lab_technician', 'senior_lab_technician']],
        'pharmacy@example.test' => ['name' => 'Demo Pharmacist', 'staff_id' => 'DEMO-PHA', 'roles' => ['pharmacist']],
        'billing@example.test' => ['name' => 'Demo Billing', 'staff_id' => 'DEMO-BIL', 'roles' => ['billing']],
        'admin@example.test' => ['name' => 'Demo Admin', 'staff_id' => 'DEMO-ADM', 'roles' => ['admin']],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('DemoUsersSeeder refuses to run when APP_ENV=production.');
        }

        $this->call([RolesAndPermissionsSeeder::class, BranchSeeder::class]);

        $branch = Branch::query()->where('code', 'BR1')->firstOrFail();
        $rows = [];

        DB::transaction(function () use ($branch, &$rows) {
            foreach (self::USERS as $email => $definition) {
                $password = Str::password(16, symbols: false);

                $user = User::query()->firstOrNew(['email' => $email]);
                $user->fill([
                    'name' => $definition['name'],
                    'staff_id' => $definition['staff_id'],
                    'password' => $password,
                ]);
                $user->is_active = true;
                $user->email_verified_at ??= now();
                $user->save();

                $user->syncRoles($definition['roles']);
                $user->syncBranches([$branch->id]);

                $rows[] = [$email, implode(', ', $definition['roles']), $password];
            }
        });

        $this->command?->warn('Demo passwords (shown once, synthetic accounts only):');
        $this->command?->table(['Email', 'Roles', 'Password'], $rows);
    }
}
