<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    AuditLogger::resolveBranchUsing(fn () => 1);

    Route::middleware(['web', 'auth', 'audit.access:patient.viewed'])->group(function () {
        Route::get('/_test/records/{record}', fn (User $record) => response()->json(['id' => $record->id]))
            ->name('test.records.show');
        Route::post('/_test/records/{record}/notes', fn (User $record) => response()->json(['ok' => true]));
        Route::get('/_test/forbidden/{record}', fn (User $record) => abort(403));
    });

    Route::middleware(['web', 'auth', 'audit.access:patient.viewed,second'])
        ->get('/_test/pair/{first}/{second}', fn (User $first, User $second) => 'ok');
});

afterEach(fn () => AuditLogger::resolveBranchUsing(null));

it('records a view with user, branch, ip and the bound entity after a successful response', function () {
    $viewer = User::factory()->create();
    $record = User::factory()->create();

    $this->actingAs($viewer)
        ->withServerVariables(['REMOTE_ADDR' => '192.168.10.5'])
        ->get("/_test/records/{$record->id}")
        ->assertOk();

    $log = AuditLog::query()->sole();
    expect($log->action)->toBe('patient.viewed')
        ->and($log->user_id)->toBe($viewer->id)
        ->and($log->branch_id)->toBe(1)
        ->and($log->ip)->toBe('192.168.10.5')
        ->and($log->entity_type)->toBe($record->getMorphClass())
        ->and($log->entity_id)->toBe((string) $record->id)
        ->and($log->metadata)->toBe(['method' => 'GET', 'route' => 'test.records.show']);
});

it('never captures the request body or query string', function () {
    $viewer = User::factory()->create();
    $record = User::factory()->create();

    $this->actingAs($viewer)->post("/_test/records/{$record->id}/notes?q=Synthetic+Query", [
        'notes' => 'Synthetic Patient complains of chest pain',
        'mobile' => '9876543210',
    ])->assertOk();

    $stored = json_encode(DB::table('audit_logs')->get());
    expect(AuditLog::query()->count())->toBe(1)
        ->and($stored)->not->toContain('chest pain')
        ->and($stored)->not->toContain('9876543210')
        ->and($stored)->not->toContain('Synthetic');
});

it('does not record failed or unauthorised requests', function () {
    $viewer = User::factory()->create();

    $this->actingAs($viewer)->get('/_test/records/999999')->assertNotFound();
    $this->actingAs($viewer)->get("/_test/forbidden/{$viewer->id}")->assertForbidden();
    auth()->logout();
    $this->get("/_test/records/{$viewer->id}")->assertRedirect();

    expect(AuditLog::query()->where('action', 'patient.viewed')->count())->toBe(0);
});

it('uses the named route parameter when one is given', function () {
    $viewer = User::factory()->create();
    [$first, $second] = User::factory()->count(2)->create();

    $this->actingAs($viewer)->get("/_test/pair/{$first->id}/{$second->id}")->assertOk();

    expect(AuditLog::query()->where('action', 'patient.viewed')->sole()->entity_id)->toBe((string) $second->id);
});
