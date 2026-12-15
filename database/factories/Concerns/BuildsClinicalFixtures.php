<?php

namespace Database\Factories\Concerns;

use App\Models\Branch;
use App\Models\User;

/**
 * Shared helpers for the Phase 1 factories. SYNTHETIC data only: invented
 * names and 90000xxxxx mobile numbers that cannot belong to a real person.
 */
trait BuildsClinicalFixtures
{
    /** @var list<string> */
    protected static array $givenNames = [
        'Aarav', 'Vivaan', 'Aditya', 'Rohan', 'Kabir', 'Ishaan', 'Arjun', 'Karthik', 'Suresh', 'Ramesh',
        'Ananya', 'Diya', 'Meera', 'Kavya', 'Lakshmi', 'Priya', 'Sneha', 'Divya', 'Pooja', 'Nandini',
    ];

    /** @var list<string> */
    protected static array $familyNames = [
        'Sharma', 'Iyer', 'Nair', 'Reddy', 'Patel', 'Gupta', 'Menon', 'Das', 'Kulkarni', 'Pillai',
        'Verma', 'Rao', 'Bose', 'Chopra', 'Naidu',
    ];

    protected static function defaultBranchId(): int
    {
        return Branch::query()->firstOrCreate(
            ['code' => 'BR1'],
            ['name' => 'Main Branch', 'is_active' => true],
        )->id;
    }

    /** Create a synthetic staff user with one role, attached to the branch. */
    protected static function staffId(int $branchId, string $role): int
    {
        return User::factory()
            ->withRoles($role)
            ->inBranch(Branch::query()->findOrFail($branchId))
            ->create()
            ->id;
    }

    protected static function fakeName(): string
    {
        return fake()->randomElement(self::$givenNames).' '.fake()->randomElement(self::$familyNames);
    }

    /** An obviously fake Indian-style mobile: 90000 followed by five digits. */
    protected static function fakeMobile(): string
    {
        return '90000'.fake()->numerify('#####');
    }

    /** A UHID like BR1-000123. */
    protected static function fakeUhid(string $prefix = 'BR1'): string
    {
        return sprintf('%s-%06d', $prefix, fake()->unique()->numberBetween(1, 999999));
    }
}
