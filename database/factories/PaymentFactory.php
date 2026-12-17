<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Models\Invoice;
use App\Models\Payment;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Payment> */
class PaymentFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Payment::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'invoice_id' => fn (array $a) => Invoice::factory()->create(['branch_id' => $a['branch_id']])->id,
            'receipt_no' => 'RCT-'.fake()->unique()->numerify('######'),
            'amount_paise' => 10000,
            'method' => PaymentMethod::Cash,
            'received_by' => fn (array $a) => self::staffId($a['branch_id'], 'billing'),
            'received_at' => now(),
        ];
    }
}
