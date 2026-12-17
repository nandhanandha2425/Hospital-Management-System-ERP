<?php

namespace Database\Factories;

use App\Enums\LabItemStatus;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LabOrderItem> */
class LabOrderItemFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = LabOrderItem::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'lab_order_id' => fn (array $a) => LabOrder::factory()->create(['branch_id' => $a['branch_id']])->id,
            'lab_test_id' => fn (array $a) => LabTest::factory()->create(['branch_id' => $a['branch_id']])->id,
            'test_code' => fn (array $a) => LabTest::acrossBranches()->findOrFail($a['lab_test_id'])->code,
            'test_name' => fn (array $a) => LabTest::acrossBranches()->findOrFail($a['lab_test_id'])->name,
            'specimen' => 'blood',
            'status' => LabItemStatus::Ordered,
        ];
    }

    public function status(LabItemStatus $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
