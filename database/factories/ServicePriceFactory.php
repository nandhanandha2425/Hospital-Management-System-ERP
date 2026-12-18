<?php

namespace Database\Factories;

use App\Enums\ServicePriceKind;
use App\Models\ServicePrice;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ServicePrice> */
class ServicePriceFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = ServicePrice::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'kind' => ServicePriceKind::Consultation,
            'ref_id' => null,
            'label' => 'Consultation (default)',
            'price_paise' => 30000,
            'is_active' => true,
        ];
    }
}
