<?php

use App\Models\AuditLog;
use App\Models\LabResult;
use Illuminate\Support\Facades\Log;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    $this->w = labWorld();
    $this->logFile = sys_get_temp_dir().'/lab-results-'.uniqid().'.log';
    config([
        'logging.default' => 'single',
        'logging.channels.single.path' => $this->logFile,
        'logging.channels.single.level' => 'debug',
    ]);
    Log::forgetChannel('single');
});

afterEach(function () {
    Log::forgetChannel('single');
    @unlink($this->logFile);
});

/**
 * Full lifecycle over HTTP with distinctive values:
 * enter v1 -> return -> re-enter v2 -> approve -> amend v3 -> approve -> doctor opens
 * -> doctor releases v3 to the patient.
 */
function runLifecycle(): LabResult
{
    $w = test()->w;
    $item = receivedItem();
    $value = fn (int $version) => LabResult::query()->where('lab_order_item_id', $item->id)->where('version', $version)->sole();

    test()->actingAs($w['tech'])->post(route('lab.results.store', $item), ['value' => '15.4321'])->assertRedirect();
    test()->actingAs($w['senior'])->post(route('lab.results.return', $value(1)), ['reason' => 'Please re-run the sample'])->assertRedirect();
    test()->actingAs($w['tech'])->post(route('lab.results.store', $item), ['value' => '16.8765'])->assertRedirect();
    test()->actingAs($w['senior'])->post(route('lab.results.approve', $value(2)))->assertRedirect();
    test()->actingAs($w['tech'])->post(route('lab.results.amend', $item), ['value' => '6.0123', 'amend_reason' => 'Wrong sample tube used'])->assertRedirect();
    test()->actingAs($w['senior2'])->post(route('lab.results.approve', $value(3)))->assertRedirect();
    test()->actingAs($w['doctor'])->get(route('lab.results.show', $item))->assertOk();
    test()->actingAs($w['doctor'])->post(route('lab.results.release', $value(3)))->assertRedirect();

    return $value(3);
}

it('writes every lab result audit row with ids-only metadata', function () {
    $v3 = runLifecycle();
    $item = $v3->item;
    $rows = AuditLog::query()->where('action', 'like', 'lab.result.%')->orderBy('id')->get();

    expect($rows->pluck('action')->all())->toBe([
        'lab.result.entered',
        'lab.result.returned',
        'lab.result.entered',
        'lab.result.approved',
        'lab.result.amended',
        'lab.result.approved',
        'lab.result.viewed',
        'lab.result.released',
    ]);

    $entered = $rows[0];
    expect($entered->user_id)->toBe($this->w['tech']->id)
        ->and($entered->metadata)->toMatchArray(['lab_order_item_id' => $item->id, 'version' => 1, 'entered_by' => $this->w['tech']->id]);

    $returned = $rows[1];
    expect($returned->user_id)->toBe($this->w['senior']->id)
        ->and($returned->reason)->toBe('Please re-run the sample')
        ->and($returned->metadata)->toMatchArray(['entered_by' => $this->w['tech']->id, 'returned_by' => $this->w['senior']->id, 'version' => 1]);

    $approved = $rows[3];
    expect($approved->user_id)->toBe($this->w['senior']->id)
        ->and($approved->metadata)->toMatchArray(['entered_by' => $this->w['tech']->id, 'approved_by' => $this->w['senior']->id, 'version' => 2]);

    $amended = $rows[4];
    expect($amended->reason)->toBe('Wrong sample tube used')
        ->and($amended->metadata)->toMatchArray(['version' => 3, 'entered_by' => $this->w['tech']->id]);

    $approvedCorrection = $rows[5];
    expect($approvedCorrection->user_id)->toBe($this->w['senior2']->id)
        ->and($approvedCorrection->entity_id)->toBe((string) $v3->id)
        ->and($approvedCorrection->metadata)->toMatchArray(['entered_by' => $this->w['tech']->id, 'approved_by' => $this->w['senior2']->id, 'version' => 3])
        ->and($approvedCorrection->metadata['superseded_result_ids'])->toHaveCount(1);

    $viewed = $rows[6];
    expect($viewed->user_id)->toBe($this->w['doctor']->id)
        ->and($viewed->metadata)->toMatchArray(['version' => 3, 'ordering_doctor' => true]);

    $released = $rows[7];
    expect($released->user_id)->toBe($this->w['doctor']->id)
        ->and($released->entity_id)->toBe((string) $v3->id)
        ->and($released->metadata)->toEqual([
            'lab_order_item_id' => $item->id,
            'lab_order_id' => $item->lab_order_id,
            'version' => 3,
            'approved_by' => $this->w['senior2']->id,
            'released_by' => $this->w['doctor']->id,
        ]);
});

it('keeps result values and patient details out of the audit trail and the log', function () {
    runLifecycle();
    $patient = $this->w['encounter']->patient;

    $audit = AuditLog::query()->get()->map(fn (AuditLog $a) => json_encode([$a->metadata, $a->reason, $a->entity_type, $a->action]))->implode("\n");
    $log = is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';

    foreach (['15.4321', '16.8765', '6.0123', $patient->name, $patient->uhid, $patient->mobile] as $secret) {
        expect($audit)->not->toContain($secret)
            ->and($log)->not->toContain($secret);
    }
});

it('leaves an intact audit chain', function () {
    runLifecycle();

    $this->artisan('audit:verify')->assertSuccessful();
});
