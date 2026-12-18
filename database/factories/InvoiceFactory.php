<?php

namespace Database\Factories;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Patient;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Invoice> */
class InvoiceFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Invoice::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'patient_id' => fn (array $a) => Patient::factory()->create(['branch_id' => $a['branch_id']])->id,
            'encounter_id' => null,
            'invoice_no' => null,
            'status' => InvoiceStatus::Draft,
            'subtotal_paise' => 0,
            'discount_paise' => 0,
            'total_paise' => 0,
            'created_by' => fn (array $a) => self::staffId($a['branch_id'], 'billing'),
        ];
    }
}
