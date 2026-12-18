<?php

namespace Database\Seeders;

use App\Enums\ServicePriceKind;
use App\Models\Branch;
use App\Models\LabTest;
use App\Models\ServicePrice;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Price list for every active branch. Idempotent (keyed by branch + kind + ref).
 *
 * IMPORTANT: every price below is a SYNTHETIC PLACEHOLDER in paise (Rs 1 = 100
 * paise), shaped like a typical Indian private-hospital tariff. It is not a real
 * tariff: the hospital must replace it with its approved price list before real use.
 * Prices of existing rows are reset to these values when the seeder is re-run.
 *
 * Run: php artisan db:seed --class=PriceListSeeder
 */
class PriceListSeeder extends Seeder
{
    public const DEFAULT_CONSULTATION_PAISE = 30000; // Rs 300

    public const DOCTOR_CONSULTATION_PAISE = 50000; // Rs 500, override for the demo doctor

    public const DOCTOR_EMAIL = 'doctor@example.test';

    /** Fallback by lab category, in paise. */
    public const CATEGORY_PRICE = [
        'Haematology' => 20000,
        'Biochemistry' => 25000,
        'Liver Function' => 30000,
        'Lipid Profile' => 35000,
        'Urine Routine' => 10000,
        'Serology' => 50000,
        'Thyroid' => 45000,
        'Immunology' => 50000,
    ];

    /** Specific prices by test code, in paise. */
    public const CODE_PRICE = [
        'HB' => 15000, 'TLC' => 15000, 'PLT' => 15000, 'RBC' => 15000, 'PCV' => 15000,
        'MCV' => 10000, 'MCH' => 10000, 'MCHC' => 10000, 'ESR' => 15000,
        'NEUT' => 10000, 'LYMPH' => 10000, 'EOS' => 10000,
        'FBS' => 10000, 'RBS' => 10000, 'PPBS' => 10000, 'HBA1C' => 60000,
        'UREA' => 20000, 'CREAT' => 25000, 'URICACID' => 25000,
        'NA' => 30000, 'K' => 30000, 'CA' => 30000,
        'CRP' => 60000, 'TSH' => 50000, 'T3' => 45000, 'T4' => 45000,
        'MP-RAPID' => 40000, 'DENGUE-NS1' => 80000, 'DENGUE-IGM' => 80000,
    ];

    public function run(): void
    {
        $this->call([BranchSeeder::class, LabTestSeeder::class]);

        $doctor = User::query()->where('email', self::DOCTOR_EMAIL)->first();

        foreach (Branch::query()->where('is_active', true)->get() as $branch) {
            $this->price($branch, ServicePriceKind::Consultation, null, 'Consultation (default)', self::DEFAULT_CONSULTATION_PAISE);

            if ($doctor !== null) {
                $this->price($branch, ServicePriceKind::Consultation, $doctor->id, 'Consultation (senior doctor)', self::DOCTOR_CONSULTATION_PAISE);
            }

            foreach (LabTest::acrossBranches()->where('branch_id', $branch->id)->get() as $test) {
                $paise = self::CODE_PRICE[$test->code] ?? self::CATEGORY_PRICE[$test->category] ?? 20000;
                $this->price($branch, ServicePriceKind::LabTest, $test->id, $test->name, $paise);
            }
        }
    }

    private function price(Branch $branch, ServicePriceKind $kind, ?int $refId, string $label, int $paise): void
    {
        ServicePrice::acrossBranches()->updateOrCreate(
            ['branch_id' => $branch->id, 'kind' => $kind->value, 'ref_id' => $refId],
            ['label' => $label, 'price_paise' => $paise, 'is_active' => true],
        );
    }
}
