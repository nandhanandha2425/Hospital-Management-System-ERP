<?php

use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('keeps one linear chain when independent logger instances interleave', function () {
    // Two "workers" with their own logger objects: neither may cache the tip.
    $workerA = new AuditLogger(app(), app('db'));
    $workerB = new AuditLogger(app(), app('db'));

    $entries = [];
    foreach (range(1, 6) as $i) {
        $entries[] = ($i % 2 ? $workerA : $workerB)->record('patient.viewed', ['patient', $i]);
    }

    foreach (array_slice($entries, 1) as $n => $entry) {
        expect($entry->prev_hash)->toBe($entries[$n]->hash);
    }

    expect(collect($entries)->pluck('prev_hash')->unique())->toHaveCount(6);
    expect(app(AuditChainVerifier::class)->verify()['ok'])->toBeTrue();
});

it('serialises writers from separate connections on the chain-head lock', function () {
    // A real second connection to the same database file: a writer that holds
    // the chain lock must block the other until it commits, so no two rows
    // can ever be chained off the same prev_hash.
    $file = tempnam(sys_get_temp_dir(), 'audit-lock-').'.sqlite';
    touch($file);

    foreach (['audit_a', 'audit_b'] as $name) {
        config(["database.connections.{$name}" => [
            'driver' => 'sqlite',
            'database' => $file,
            'prefix' => '',
            'foreign_key_constraints' => false,
            'busy_timeout' => 50,
        ]]);
    }

    Artisan::call('migrate', [
        '--database' => 'audit_a',
        '--path' => 'database/migrations/2026_12_15_000100_create_audit_logs_table.php',
        '--force' => true,
    ]);

    $a = app(AuditLogger::class)->usingConnection('audit_a');
    $b = app(AuditLogger::class)->usingConnection('audit_b');

    $a->record('auth.login');

    $connA = DB::connection('audit_a');
    $connA->beginTransaction();
    $held = $a->record('patient.viewed', ['patient', 1]); // A now holds the lock

    expect(fn () => $b->record('patient.viewed', ['patient', 2]))
        ->toThrow(QueryException::class, 'locked');

    $connA->commit();

    $after = $b->record('patient.viewed', ['patient', 2]);

    expect($after->prev_hash)->toBe($held->hash)
        ->and(DB::connection('audit_b')->table('audit_logs')->count())->toBe(3)
        ->and(app(AuditChainVerifier::class)->verify('audit_b')['ok'])->toBeTrue();

    DB::purge('audit_a');
    DB::purge('audit_b');
    @unlink($file);
});

it('uses a locking read of the chain head on MySQL', function () {
    $connection = DB::connection();
    $query = $connection->table('audit_chain_heads')->where('id', 1)->lockForUpdate();
    $mysqlSql = (new MySqlGrammar($connection))->compileSelect($query);
    $sqliteSql = (new SQLiteGrammar($connection))->compileSelect($query);

    expect($mysqlSql)->toEndWith('for update')
        ->and($sqliteSql)->not->toContain('for update'); // The head UPDATE takes the lock on SQLite.
});
