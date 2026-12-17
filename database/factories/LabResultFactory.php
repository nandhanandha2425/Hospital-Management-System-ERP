<?php

namespace Database\Factories;

use App\Enums\LabFlag;
use App\Enums\LabResultStatus;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LabResult> */
class LabResultFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = LabResult::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'lab_order_item_id' => fn (array $a) => LabOrderItem::factory()->create(['branch_id' => $a['branch_id']])->id,
            'version' => 1,
            'status' => LabResultStatus::Entered,
            'value' => '14.2',
            'unit' => 'g/dL',
            'ref_range' => '13.0 - 17.0',
            'flag' => LabFlag::Normal,
            'comment' => null,
            'entered_by' => fn (array $a) => self::staffId($a['branch_id'], 'lab_technician'),
            'entered_at' => now(),
        ];
    }

    /** Approved by a DIFFERENT user than the one who entered it. */
    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => LabResultStatus::Approved,
            'approved_by' => fn (array $a) => self::staffId($a['branch_id'], 'lab_technician'),
            'approved_at' => now(),
        ]);
    }
}
