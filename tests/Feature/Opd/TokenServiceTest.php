<?php

use App\Models\Encounter;
use App\Models\TokenCounter;
use App\Services\Opd\TokenService;
use Tests\Feature\Opd\OpdFixtures;

uses(OpdFixtures::class);

beforeEach(function () {
    $this->setUpOpd();
    $this->actingAs($this->reception);
    $this->tokens = app(TokenService::class);
});

it('issues 1, 2, 3 for a doctor and creates the counter row with the branch', function () {
    $issued = array_map(fn () => $this->tokens->next($this->doctor, '2026-12-15', $this->branch), range(1, 3));

    expect($issued)->toBe([1, 2, 3]);
    $counter = TokenCounter::query()->sole();
    expect($counter->branch_id)->toBe($this->branch->id)
        ->and($counter->doctor_id)->toBe($this->doctor->id)
        ->and($counter->token_date->toDateString())->toBe('2026-12-15')
        ->and($counter->last_no)->toBe(3);
});

it('keeps doctors independent when calls interleave', function () {
    $other = $this->staff('doctor');

    $sequence = [
        $this->tokens->next($this->doctor, '2026-12-15', $this->branch),
        $this->tokens->next($other, '2026-12-15', $this->branch),
        $this->tokens->next($this->doctor, '2026-12-15', $this->branch),
        $this->tokens->next($other, '2026-12-15', $this->branch),
        $this->tokens->next($other, '2026-12-15', $this->branch),
        $this->tokens->next($this->doctor, '2026-12-15', $this->branch),
    ];

    expect($sequence)->toBe([1, 1, 2, 2, 3, 3])
        ->and(TokenCounter::query()->count())->toBe(2);
});

it('resets daily with a new counter row and leaves the old day untouched', function () {
    $this->tokens->next($this->doctor, '2026-12-15', $this->branch);
    $this->tokens->next($this->doctor, '2026-12-15', $this->branch);

    $this->travelTo($this->ist('09:00', '2026-12-16'));
    expect($this->tokens->next($this->doctor, now(), $this->branch))->toBe(1);

    expect(TokenCounter::query()->orderBy('id')->pluck('last_no')->all())->toBe([2, 1]);
});

it('uses the hospital-local day, not the UTC day', function () {
    // 2026-12-15 23:30 UTC is already 2026-12-16 05:00 in India.
    $this->travelTo(now()->setTimezone('UTC')->setTime(23, 30));

    $this->tokens->next($this->doctor, now(), $this->branch);

    expect(TokenCounter::query()->sole()->token_date->toDateString())->toBe('2026-12-16');
});

it('never reuses a number already issued, even if the counter is behind', function () {
    Encounter::factory()->create([
        'branch_id' => $this->branch->id, 'doctor_id' => $this->doctor->id,
        'token_date' => '2026-12-15', 'token_no' => 5,
    ]);

    expect($this->tokens->next($this->doctor, '2026-12-15', $this->branch))->toBe(6);

    Encounter::factory()->create([
        'branch_id' => $this->branch->id, 'doctor_id' => $this->doctor->id,
        'token_date' => '2026-12-15', 'token_no' => 6,
    ]);
    TokenCounter::query()->update(['last_no' => 0]); // simulate a damaged counter
    expect($this->tokens->next($this->doctor, '2026-12-15', $this->branch))->toBe(7);
});

it('labels tokens as T-01', function () {
    expect(TokenService::label(1))->toBe('T-01')->and(TokenService::label(123))->toBe('T-123');
});
