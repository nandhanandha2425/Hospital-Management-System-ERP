<?php

namespace Database\Seeders;

use App\Models\Bed;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\User;
use App\Models\Ward;
use App\Services\Inpatient\AdmissionService;
use Database\Seeders\Support\DemoRoster;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/**
 * SYNTHETIC demo data for Phase 4 (in-patient): three wards with their beds
 * (one bed out of service) and four of the demo patients already admitted.
 *
 * Wards and beds are set up here because Phase 4 has no bed-management screen.
 * The admissions go through AdmissionService, as `reception@example.test`, so
 * the history and the audit trail are real rows, not shortcuts.
 *
 * Refuses to run in production. Does nothing when the branch already has wards,
 * and skips with a message when the demo staff or demo patients are missing.
 *
 * Run: php artisan db:seed --class=Phase4DemoSeeder
 */
class Phase4DemoSeeder extends Seeder
{
    /** Ward name => bed codes. */
    public const WARDS = [
        'General Ward' => ['G-01', 'G-02', 'G-03', 'G-04', 'G-05', 'G-06', 'G-07', 'G-08'],
        'Private Rooms' => ['P-01', 'P-02', 'P-03', 'P-04'],
        'ICU' => ['ICU-01', 'ICU-02', 'ICU-03', 'ICU-04'],
    ];

    /** The one bed that starts out of service (under maintenance). */
    public const OUT_OF_SERVICE = 'ICU-04';

    /** Patient number => [bed, reason]. Numbers count from the end of the demo roster. */
    private const ADMISSIONS = [
        ['G-01', 'Fever with breathlessness, under observation'],
        ['G-02', 'Post-operative care after hernia repair'],
        ['P-01', 'Dehydration needing intravenous fluids'],
        ['ICU-01', 'Chest pain, monitoring'],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Phase4DemoSeeder refuses to run when APP_ENV=production.');
        }

        $branch = Branch::query()->where('code', 'BR1')->firstOrFail();
        if (Ward::acrossBranches()->where('branch_id', $branch->id)->exists()) {
            $this->command?->info('Phase 4 demo wards already exist; nothing to do.');

            return;
        }

        $reception = User::query()->where('email', 'reception@example.test')->first();
        $doctor = User::query()->where('email', 'doctor@example.test')->first();
        $patients = Patient::acrossBranches()
            ->where('branch_id', $branch->id)->whereNull('merged_into_id')
            ->whereBetween('mobile', [DemoRoster::MOBILE_MIN, DemoRoster::MOBILE_MAX])
            ->orderByDesc('id')->limit(count(self::ADMISSIONS))->get()->values();

        if ($reception === null || $doctor === null || $patients->count() < count(self::ADMISSIONS)) {
            $this->command?->warn('Phase 4 demo skipped: run DemoUsersSeeder and Phase1DemoSeeder first (needs the demo reception and doctor users and the demo patients).');

            return;
        }

        $bedIds = [];
        foreach (self::WARDS as $wardName => $codes) {
            $ward = Ward::query()->create(['branch_id' => $branch->id, 'name' => $wardName, 'is_active' => true]);
            foreach ($codes as $code) {
                $bed = Bed::query()->create([
                    'branch_id' => $branch->id,
                    'ward_id' => $ward->id,
                    'code' => $code,
                    'is_active' => $code !== self::OUT_OF_SERVICE,
                ]);
                $bedIds[$code] = $bed->id;
            }
        }

        // Act as the demo receptionist so the audit rows name who admitted each patient.
        $service = app(AdmissionService::class);
        Auth::setUser($reception);
        try {
            foreach (self::ADMISSIONS as $i => [$code, $reason]) {
                $service->admit($patients[$i], $bedIds[$code], $reception, $doctor->id, $reason);
            }
        } finally {
            Auth::forgetUser();
        }

        $this->command?->info('Phase 4 demo data seeded: 3 wards, '.count($bedIds).' beds, '.count(self::ADMISSIONS).' admissions.');
    }
}
