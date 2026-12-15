<?php

use App\Services\Audit\AuditHasher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->exportDir = sys_get_temp_dir().'/audit-export-test-'.uniqid();
    config(['audit.export_path' => $this->exportDir]);
});

afterEach(function () {
    File::deleteDirectory($this->exportDir);
    CarbonImmutable::setTestNow();
});

function readAuditExport(string $path): array
{
    return collect(explode("\n", trim((string) gzdecode((string) file_get_contents($path)))))
        ->filter()
        ->map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR))
        ->values()
        ->all();
}

it('writes the chosen UTC day as gzipped JSONL with hashes intact', function () {
    CarbonImmutable::setTestNow('2026-12-13 23:59:59.900000');
    audit('patient.viewed', ['patient', 1]);
    CarbonImmutable::setTestNow('2026-12-14 00:00:00.000000');
    $first = audit('patient.viewed', ['patient', 2]);
    CarbonImmutable::setTestNow('2026-12-14 23:59:59.999999');
    $second = audit('refund.issued', ['refund', 5], 'Duplicate charge', ['invoice_id' => 77]);
    CarbonImmutable::setTestNow('2026-12-15 00:00:00.000001');
    audit('patient.viewed', ['patient', 3]);

    $this->artisan('audit:export', ['date' => '2026-12-14'])
        ->expectsOutputToContain('Exported 2 audit rows')
        ->assertSuccessful();

    $path = $this->exportDir.'/audit-2026-12-14.jsonl.gz';
    $rows = readAuditExport($path);

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'id'))->toBe([$first->id, $second->id])
        ->and($rows[1])->toMatchArray([
            'action' => 'refund.issued',
            'entity_type' => 'refund',
            'entity_id' => '5',
            'reason' => 'Duplicate charge',
            'metadata' => '{"invoice_id":77}',
            'prev_hash' => $first->hash,
            'hash' => $second->hash,
        ])
        ->and(AuditHasher::hash($rows[1]))->toBe($second->hash)
        ->and($rows[1]['prev_hash'])->toBe($rows[0]['hash']);
});

it('defaults to yesterday (UTC) and writes an empty file when there is nothing', function () {
    CarbonImmutable::setTestNow('2026-12-15 09:00:00');

    $this->artisan('audit:export')->assertSuccessful();

    expect(readAuditExport($this->exportDir.'/audit-2026-12-14.jsonl.gz'))->toBe([]);
});

it('rejects a malformed date', function () {
    $this->artisan('audit:export', ['date' => '14-12-2026'])->assertExitCode(2);
    $this->artisan('audit:export', ['date' => '2026-02-30'])->assertExitCode(2);

    expect(DB::table('audit_logs')->count())->toBe(0);
});
