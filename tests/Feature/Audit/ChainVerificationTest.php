<?php

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditHasher;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->ids = collect(range(1, 5))->map(fn ($i) => audit('patient.viewed', ['patient', $i])->id)->all();
});

it('passes on an untouched chain', function () {
    $this->artisan('audit:verify')
        ->expectsOutputToContain('Audit chain OK: 5 rows verified')
        ->assertSuccessful();
});

it('passes on an empty table', function () {
    DB::table('audit_logs')->delete();
    DB::table('audit_chain_heads')->update(['last_log_id' => null, 'last_hash' => str_repeat('0', 64)]);

    $this->artisan('audit:verify')->assertSuccessful();
});

it('detects a field changed with a raw DB update and names the row', function () {
    DB::table('audit_logs')->where('id', $this->ids[2])->update(['entity_id' => '999']);

    $this->artisan('audit:verify')
        ->expectsOutputToContain("BROKEN at row id {$this->ids[2]}")
        ->assertFailed();
});

it('detects a row whose hash was recomputed after tampering (next link breaks)', function () {
    $row = (array) DB::table('audit_logs')->find($this->ids[1]);
    $row['reason'] = 'rewritten';
    DB::table('audit_logs')->where('id', $row['id'])->update(['reason' => 'rewritten', 'hash' => AuditHasher::hash($row)]);

    $this->artisan('audit:verify')
        ->expectsOutputToContain("BROKEN at row id {$this->ids[2]}")
        ->assertFailed();
});

it('detects a deleted row in the middle', function () {
    DB::table('audit_logs')->where('id', $this->ids[3])->delete();

    $result = app(AuditChainVerifier::class)->verify();

    expect($result['ok'])->toBeFalse()
        ->and($result['broken_id'])->toBe($this->ids[4]);
});

it('detects rows removed from the end via the chain head', function () {
    DB::table('audit_logs')->where('id', '>=', $this->ids[3])->delete();

    $this->artisan('audit:verify')
        ->expectsOutputToContain('chain head does not match')
        ->assertFailed();
});

it('detects a row inserted out of band', function () {
    $forged = [
        'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        'action' => 'refund.issued',
        'prev_hash' => str_repeat('f', 64),
    ];
    $forged['hash'] = AuditHasher::hash($forged);
    $id = DB::table('audit_logs')->insertGetId($forged);

    $result = app(AuditChainVerifier::class)->verify();
    expect($result['ok'])->toBeFalse()->and($result['broken_id'])->toBe($id);
});
