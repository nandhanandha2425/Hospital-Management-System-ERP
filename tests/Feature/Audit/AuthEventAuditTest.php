<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

it('records auth.login for the user who signed in', function () {
    $user = User::factory()->create();

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

    $log = AuditLog::query()->where('action', 'auth.login')->sole();
    expect($log->user_id)->toBe($user->id)
        ->and($log->entity_id)->toBe((string) $user->id)
        ->and($log->metadata)->toMatchArray(['guard' => 'web', 'remember' => false]);
});

it('records auth.logout', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post('/logout')->assertRedirect();

    expect(AuditLog::query()->where('action', 'auth.logout')->sole()->user_id)->toBe($user->id);
});

it('records auth.failed with a salted email hash and never the email or password', function () {
    $user = User::factory()->create(['email' => 'synthetic.user@example.test']);

    $this->post('/login', ['email' => 'synthetic.user@example.test', 'password' => 'Wrong-Secret-123']);

    $log = AuditLog::query()->where('action', 'auth.failed')->sole();
    $expectedHash = app(AuditLogger::class)->hashIdentifier(' Synthetic.User@Example.test ');

    expect($log->user_id)->toBeNull()
        ->and($log->metadata['email_hash'])->toBe($expectedHash)
        ->and($log->metadata['email_hash'])->not->toBe(hash('sha256', 'synthetic.user@example.test'))
        ->and($log->metadata['known_user'])->toBeTrue()
        ->and($log->entity_id)->toBe((string) $user->id);

    $stored = strtolower(json_encode(DB::table('audit_logs')->get()));
    expect($stored)->not->toContain('synthetic.user')
        ->and($stored)->not->toContain('wrong-secret');
});

it('records auth.failed for unknown accounts', function () {
    $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'x']);

    $log = AuditLog::query()->where('action', 'auth.failed')->sole();
    expect($log->entity_id)->toBeNull()->and($log->metadata['known_user'])->toBeFalse();
});

it('records auth.lockout when the rate limiter trips', function () {
    foreach (range(1, 6) as $_) {
        $this->post('/login', ['email' => 'locked@example.test', 'password' => 'bad']);
    }

    $log = AuditLog::query()->where('action', 'auth.lockout')->first();

    expect($log)->not->toBeNull()
        ->and($log->metadata['email_hash'])->toBe(app(AuditLogger::class)->hashIdentifier('locked@example.test'))
        ->and(AuditLog::query()->where('action', 'auth.failed')->count())->toBe(5);

    $this->artisan('audit:verify')->assertSuccessful();
});
