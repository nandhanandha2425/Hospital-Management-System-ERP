<?php

namespace Database\Factories;

use App\Models\TokenCounter;
use Database\Factories\Concerns\BuildsClinicalFixtures;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TokenCounter>
 */
class TokenCounterFactory extends Factory
{
    use BuildsClinicalFixtures;

    protected $model = TokenCounter::class;

    public function definition(): array
    {
        return [
            'branch_id' => fn () => self::defaultBranchId(),
            'doctor_id' => fn (array $attrs) => self::staffId($attrs['branch_id'], 'doctor'),
            'token_date' => now()->toDateString(),
            'last_no' => 0,
        ];
    }
}
