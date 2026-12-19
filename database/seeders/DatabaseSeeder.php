<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database. Synthetic data only: DemoUsersSeeder
     * refuses to run when APP_ENV=production. In production run
     * `php artisan permissions:sync` and `php artisan db:seed --class=BranchSeeder`.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Refusing to seed demo data when APP_ENV=production.');
        }

        $this->call([
            RolesAndPermissionsSeeder::class,
            BranchSeeder::class,
            DemoUsersSeeder::class,
            Phase1DemoSeeder::class, // synthetic demo data; no-op once demo patients exist
            LabTestSeeder::class,
            MedicineSeeder::class,
            Phase2DemoSeeder::class, // synthetic demo orders; no-op once they exist
            PriceListSeeder::class, // synthetic placeholder prices
            PharmacyStockSeeder::class, // synthetic batches and receipt ledger rows
            Phase3DemoSeeder::class, // synthetic dispensings, invoices, refunds; no-op once they exist
            Phase4DemoSeeder::class, // synthetic wards, beds and admissions; no-op once wards exist
        ]);
    }
}
