<?php

use App\Models\Branch;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoUsersSeeder;
use Illuminate\Support\Facades\Hash;

it('seeds BR1, the roles and one synthetic user per role plus a senior lab tech', function () {
    $this->seed(DemoUsersSeeder::class);

    expect(Branch::query()->where('code', 'BR1')->sole()->name)->toBe('Main Branch');

    foreach (DemoUsersSeeder::USERS as $email => $definition) {
        $user = User::query()->where('email', $email)->sole();
        expect(str_ends_with($email, '@example.test'))->toBeTrue()
            ->and($user->roleNames())->toEqualCanonicalizing($definition['roles'])
            ->and($user->branches()->pluck('code')->all())->toBe(['BR1'])
            ->and(Hash::check('password', $user->password))->toBeFalse();
    }

    expect(User::query()->where('email', 'senior.lab@example.test')->sole()->hasPermission('lab.results.approve'))->toBeTrue()
        ->and(User::query()->where('email', 'lab@example.test')->sole()->hasPermission('lab.results.approve'))->toBeFalse();
});

it('is idempotent', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::query()->count())->toBe(count(DemoUsersSeeder::USERS))
        ->and(Branch::query()->count())->toBe(1);
});

it('refuses to run in production', function (string $seeder) {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new $seeder)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'production');
    expect(User::query()->count())->toBe(0);
})->with([DemoUsersSeeder::class, DatabaseSeeder::class]);
