<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditHasher;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\InvalidAuditEntry;
use App\Support\Facades\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

afterEach(fn () => AuditLogger::resolveBranchUsing(null));

it('records an entry with all row fields and links it to the genesis hash', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $log = audit()->record('patient.duplicate_override', $user, 'Same person, re-registered', [
        'matched_patient_id' => 42,
        'fields' => ['first_name', 'dob'],
    ]);

    expect($log)->toBeInstanceOf(AuditLog::class)
        ->and($log->action)->toBe('patient.duplicate_override')
        ->and($log->user_id)->toBe($user->id)
        ->and($log->entity_type)->toBe($user->getMorphClass())
        ->and($log->entity_id)->toBe((string) $user->id)
        ->and($log->reason)->toBe('Same person, re-registered')
        ->and($log->metadata)->toBe(['fields' => ['first_name', 'dob'], 'matched_patient_id' => 42])
        ->and($log->prev_hash)->toBe(str_repeat('0', 64))
        ->and($log->hash)->toHaveLength(64)
        ->and($log->hash)->toBe(AuditHasher::hash(DB::table('audit_logs')->find($log->id)));

    $raw = DB::table('audit_logs')->find($log->id);
    expect($raw->occurred_at)->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/')
        ->and(json_decode($raw->metadata, true, flags: JSON_THROW_ON_ERROR))->toEqual(['fields' => ['first_name', 'dob'], 'matched_patient_id' => 42]);
});

it('accepts a SHA-256 identifier hash containing a run of digits', function () {
    $hash = str_repeat('a', 52).'612345678901';

    expect(audit('auth.login_failed', metadata: ['email_hash' => $hash])->metadata)->toBe(['email_hash' => $hash]);
});

it('chains each entry to the previous hash and advances the head', function () {
    $a = audit('auth.login');
    $b = audit('patient.viewed', ['patient', 7]);
    $c = Audit::record('refund.issued', ['refund', 'R-9'], 'Duplicate charge');

    expect($b->prev_hash)->toBe($a->hash)
        ->and($c->prev_hash)->toBe($b->hash)
        ->and($b->entity_type)->toBe('patient')
        ->and($b->entity_id)->toBe('7');

    $head = DB::table('audit_chain_heads')->find(1);
    expect($head->last_hash)->toBe($c->hash)
        ->and((int) $head->last_log_id)->toBe($c->id);

    $this->artisan('audit:verify')->assertSuccessful();
});

it('resolves user, branch, ip and a hashed user agent from the request', function () {
    $user = User::factory()->create();
    AuditLogger::resolveBranchUsing(fn ($request, $u) => $u ? 3 : null);

    Route::post('/_test/audit-action', function () {
        audit()->record('lab.result.approved', ['lab_result', 5]);

        return response()->noContent();
    })->middleware('web');

    $this->actingAs($user)
        ->withHeader('User-Agent', 'SyntheticBrowser/1.0')
        ->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
        ->post('/_test/audit-action')
        ->assertNoContent();

    $log = AuditLog::query()->sole();
    expect($log->user_id)->toBe($user->id)
        ->and($log->branch_id)->toBe(3)
        ->and($log->ip)->toBe('10.1.2.3')
        ->and($log->user_agent_hash)->toBe(hash('sha256', 'SyntheticBrowser/1.0'));

    expect(json_encode(DB::table('audit_logs')->first()))->not->toContain('SyntheticBrowser');
});

it('falls back to the request branch attribute when no resolver is set', function () {
    AuditLogger::resolveBranchUsing(null); // RbacServiceProvider registers one at boot
    request()->attributes->set('branch_id', 9);

    expect(audit('patient.viewed')->branch_id)->toBe(9);
});

it('masks phone numbers, emails and aadhaar numbers in reasons', function () {
    $log = audit()->record('patient.duplicate_override', reason: 'Called 9876543210 and asked test@example.com, ID 1234 5678 9012');

    expect($log->reason)->toBe('Called [MOBILE] and asked [EMAIL], ID [AADHAAR]');
});

it('rejects malformed action names', function (string $action) {
    audit()->record($action);
})->throws(InvalidAuditEntry::class)->with(['Patient.Viewed', 'viewed', 'patient viewed', 'patient.', '']);

it('rejects metadata that could hold personal data', function (array $metadata) {
    audit()->record('patient.updated', ['patient', 1], metadata: $metadata);
})->throws(InvalidAuditEntry::class)->with([
    'name key' => [['first_name' => 'Synthetic']],
    'camel key' => [['patientName' => 'x']],
    'mobile key' => [['mobile' => '9876543210']],
    'nested key' => [['changes' => ['dob' => '1990-01-01']]],
    'free text value' => [['comment' => 'Patient Ravi Kumar']],
    'phone-like value' => [['ref' => '9876543210']],
    'aadhaar-like value' => [['ref' => '123456789012']],
    'email value' => [['ref' => 'a.b@example.com']],
    'password key' => [['password' => 'x']],
    'object value' => [['when' => now()]],
]);

it('accepts ids, flags, counts, hashes and field names in metadata', function () {
    $log = audit()->record('patient.updated', ['patient', 1], metadata: [
        'fields' => ['first_name', 'mobile', 'address'],
        'uhid' => 'BR1-000001',
        'count' => 2,
        'override' => true,
        'email_hash' => str_repeat('a', 64),
    ]);

    expect($log->metadata['fields'])->toBe(['first_name', 'mobile', 'address']);
});

it('writes nothing when the surrounding business transaction rolls back', function () {
    audit('auth.login');

    try {
        DB::transaction(function () {
            audit('patient.created', ['patient', 1]);
            throw new RuntimeException('business failure');
        });
    } catch (RuntimeException) {
    }

    $next = audit('patient.viewed', ['patient', 1]);

    expect(AuditLog::query()->count())->toBe(2)
        ->and($next->prev_hash)->toBe(AuditLog::query()->orderBy('id')->first()->hash);
    $this->artisan('audit:verify')->assertSuccessful();
});
