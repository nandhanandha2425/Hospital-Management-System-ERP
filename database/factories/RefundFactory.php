<?php

namespace Database\Factories;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Refund> */
class RefundFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = Refund::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'payment_id' => fn (array $a) => Payment::factory()->create(['branch_id' => $a['branch_id']])->id,
            'invoice_id' => fn (array $a) => Payment::acrossBranches()->findOrFail($a['payment_id'])->invoice_id,
            'amount_paise' => 5000,
            'reason' => 'Synthetic refund reason',
            'status' => RefundStatus::Requested,
            'requested_by' => fn (array $a) => self::staffId($a['branch_id'], 'billing'),
            'requested_at' => now(),
        ];
    }
}
