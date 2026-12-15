<?php

use App\Models\AuditLog;
use App\Services\Audit\AppendOnlyViolation;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->log = audit('patient.viewed', ['patient', 1]);
    $this->snapshot = DB::table('audit_logs')->get();
});

afterEach(function () {
    // Whatever was attempted, the stored rows are untouched.
    expect(DB::table('audit_logs')->get())->toEqual($this->snapshot);
});

it('blocks writes through the model and the Eloquent builder', function (Closure $attempt) {
    $attempt($this->log);
})->throws(AppendOnlyViolation::class)->with([
    'save new' => [fn () => (new AuditLog)->save()],
    'save existing' => [fn (AuditLog $log) => $log->save()],
    'model update' => [fn (AuditLog $log) => $log->update(['action' => 'x.y'])],
    'model delete' => [fn (AuditLog $log) => $log->delete()],
    'model forceDelete' => [fn (AuditLog $log) => $log->forceDelete()],
    'model touch' => [fn (AuditLog $log) => $log->touch()],
    'destroy' => [fn (AuditLog $log) => AuditLog::destroy($log->id)],
    'create' => [fn () => AuditLog::query()->create(['action' => 'x.y'])],
    'forceCreate' => [fn () => AuditLog::query()->forceCreate(['action' => 'x.y'])],
    'query update' => [fn () => AuditLog::query()->update(['action' => 'x.y'])],
    'where update' => [fn (AuditLog $log) => AuditLog::query()->whereKey($log->id)->update(['reason' => 'x'])],
    'query delete' => [fn () => AuditLog::query()->delete()],
    'query forceDelete' => [fn () => AuditLog::query()->forceDelete()],
    'truncate' => [fn () => AuditLog::truncate()],
    'insert' => [fn () => AuditLog::query()->insert(['action' => 'x.y'])],
    'insertGetId' => [fn () => AuditLog::query()->insertGetId(['action' => 'x.y'])],
    'upsert' => [fn () => AuditLog::query()->upsert([['id' => 1, 'action' => 'x.y']], ['id'])],
    'updateOrInsert' => [fn () => AuditLog::query()->updateOrInsert(['id' => 1], ['action' => 'x.y'])],
    'increment' => [fn () => AuditLog::query()->increment('user_id')],
    'decrement' => [fn () => AuditLog::query()->decrement('user_id')],
]);

it('exposes no mutators or mass-assignable attributes', function () {
    $methods = collect(get_class_methods(AuditLog::class))
        ->filter(fn (string $m) => preg_match('/^set.+Attribute$/', $m));

    expect($methods)->toBeEmpty()
        ->and((new AuditLog)->getGuarded())->toBe(['*'])
        ->and((new AuditLog)->usesTimestamps())->toBeFalse();
});
