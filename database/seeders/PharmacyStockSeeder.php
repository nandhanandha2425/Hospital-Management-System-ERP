<?php

namespace Database\Seeders;

use App\Enums\StockMovementType;
use App\Models\Branch;
use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * SYNTHETIC stock for every medicine in the catalogue, 1-3 batches each, for
 * every active branch. Batches are created through Eloquent (not StockService,
 * which needs an authenticated actor) together with a matching `receipt`
 * ledger row, so the ledger sum equals `quantity_on_hand`. Received by the demo
 * pharmacist. Idempotent: a batch (branch + medicine + batch_no) that exists is
 * left untouched, so re-running never resets stock that was dispensed since.
 *
 * Deliberate edge cases (relative to the day the seeder first runs):
 * Ciprofloxacin 500 mg is low stock (12 units); Azithromycin has a batch that
 * expires in 20 days; Ibuprofen has an already-expired batch with stock;
 * Doxycycline has an inactive (quarantined) batch.
 *
 * Run: php artisan db:seed --class=PharmacyStockSeeder
 */
class PharmacyStockSeeder extends Seeder
{
    public const PHARMACIST_EMAIL = 'pharmacy@example.test';

    /** Typical selling price per unit in paise, by dosage form (synthetic). */
    private const FORM_PRICE = [
        'tablet' => 300, 'capsule' => 500, 'syrup' => 6500, 'injection' => 4500, 'powder' => 2000,
        'ointment' => 7500, 'cream' => 8000, 'gel' => 9000, 'lotion' => 9500, 'eye drops' => 6000,
    ];

    public function run(): void
    {
        $this->call([BranchSeeder::class, MedicineSeeder::class]);

        $pharmacist = User::query()->where('email', self::PHARMACIST_EMAIL)->first();

        if ($pharmacist === null) {
            $this->command?->warn('Pharmacy stock skipped: run DemoUsersSeeder first (needs pharmacy@example.test).');

            return;
        }

        $today = CarbonImmutable::now(config('app.timezone') ?: 'UTC')->startOfDay();
        $created = 0;

        DB::transaction(function () use ($pharmacist, $today, &$created) {
            foreach (Branch::query()->where('is_active', true)->get() as $branch) {
                $medicines = Medicine::acrossBranches()->where('branch_id', $branch->id)->orderBy('id')->get();

                foreach ($medicines->values() as $index => $medicine) {
                    foreach ($this->plan($medicine, $index) as $position => [$qty, $expiryOffsetDays, $active]) {
                        $created += $this->batch($branch, $medicine, $pharmacist, $position, $qty, $today->addDays($expiryOffsetDays), $active, $index);
                    }
                }
            }
        });

        $this->command?->info("Pharmacy stock seeded: {$created} new batches.");
    }

    /**
     * @return list<array{0: int, 1: int, 2: bool}> quantity, expiry offset in days from today, active
     */
    private function plan(Medicine $medicine, int $index): array
    {
        $key = $medicine->name.'|'.$medicine->strength;

        return match ($key) {
            'Ciprofloxacin|500 mg' => [[12, 400, true]],
            'Azithromycin|500 mg' => [[150, 20, true], [200, 500, true]],
            'Ibuprofen|400 mg' => [[40, -10, true], [180, 450, true]],
            'Doxycycline|100 mg' => [[60, 300, false], [120, 420, true]],
            default => match ($index % 3) {
                // The earliest-expiring batch is deliberately not the first one received (FEFO).
                0 => [[300, 420, true]],
                1 => [[250, 600, true], [180, 240, true]],
                default => [[400, 650, true], [120, 200, true], [260, 520, true]],
            },
        };
    }

    private function batch(Branch $branch, Medicine $medicine, User $pharmacist, int $position, int $qty, CarbonImmutable $expiry, bool $active, int $index): int
    {
        $batchNo = sprintf('SYN-%05d-%s', $medicine->id, chr(65 + $position));

        if (MedicineBatch::acrossBranches()->where(['branch_id' => $branch->id, 'medicine_id' => $medicine->id, 'batch_no' => $batchNo])->exists()) {
            return 0;
        }

        $base = self::FORM_PRICE[$medicine->form] ?? 1000;
        $price = $base + (($index * 37 + $position * 50) % 400);
        $receivedAt = CarbonImmutable::now()->subDays(30 + $position * 10);

        $batch = MedicineBatch::query()->create([
            'branch_id' => $branch->id,
            'medicine_id' => $medicine->id,
            'batch_no' => $batchNo,
            'expiry_date' => $expiry->toDateString(),
            'unit_price_paise' => $price,
            'received_quantity' => $qty,
            'quantity_on_hand' => $qty,
            'supplier_name' => 'Synthetic Pharma Supplies',
            'received_at' => $receivedAt,
            'received_by' => $pharmacist->id,
            'is_active' => $active,
        ]);

        StockMovement::query()->create([
            'branch_id' => $branch->id,
            'medicine_batch_id' => $batch->id,
            'type' => StockMovementType::Receipt,
            'quantity' => $qty,
            'balance_after' => $qty,
            'reason' => null,
            'reference_type' => null,
            'reference_id' => null,
            'user_id' => $pharmacist->id,
            'occurred_at' => $receivedAt,
        ]);

        return 1;
    }
}
