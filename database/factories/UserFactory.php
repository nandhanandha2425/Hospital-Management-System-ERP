<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\PermissionSynchronizer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }

    /**
     * Give the user roles and/or bundles (role rows are synced from config if missing).
     */
    public function withRoles(string ...$names): static
    {
        return $this->afterCreating(function (User $user) use ($names) {
            if (Role::query()->whereIn('name', $names)->count() !== count(array_unique($names))) {
                app(PermissionSynchronizer::class)->sync();
            }

            $user->roles()->syncWithoutDetaching(Role::query()->whereIn('name', $names)->pluck('id')->all());
            $user->unsetRelation('roles');
        });
    }

    /**
     * Attach the user to branches (the BR1 main branch is created when none is given).
     */
    public function inBranch(Branch ...$branches): static
    {
        return $this->afterCreating(function (User $user) use ($branches) {
            if ($branches === []) {
                $branches = [Branch::query()->firstOrCreate(['code' => 'BR1'], ['name' => 'Main Branch', 'is_active' => true])];
            }

            $user->branches()->syncWithoutDetaching(array_map(fn (Branch $b) => $b->id, $branches));
            $user->unsetRelation('branches');
        });
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
