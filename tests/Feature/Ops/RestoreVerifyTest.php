<?php

use App\Models\AuditLog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

it('passes on a seeded database and prints counts only, never patient details', function () {
    $this->seed(DatabaseSeeder::class);
    $name = DB::table('patients')->value('name');

    $this->artisan('restore:verify', ['--expect-data' => true])
        ->expectsOutputToContain('Restore check passed')
        ->expectsOutputToContain('every admitted patient holds exactly one bed')
        ->doesntExpectOutputToContain($name)
        ->assertSuccessful();
});

it('fails when data was expected but the database is empty', function () {
    $this->artisan('restore:verify', ['--expect-data' => true])
        ->expectsOutputToContain('MISSING: patients is empty')
        ->assertFailed();
    // Without --expect-data an empty (fresh) database has nothing broken.
    $this->artisan('restore:verify')->assertSuccessful();
});

it('fails when a record points at the wrong parent', function () {
    $this->seed(DatabaseSeeder::class);

    // Foreign keys stop a missing parent; a restore can still scramble which parent a row points at.
    $refund = DB::table('refunds')->first();
    DB::table('refunds')->where('id', $refund->id)->update(['invoice_id' => DB::table('invoices')->where('id', '<>', $refund->invoice_id)->value('id')]);

    $this->artisan('restore:verify')
        ->expectsOutputToContain('every refund belongs to a payment of the same invoice (1 broken)')
        ->assertFailed();
});

it('fails when an admitted patient holds no bed', function () {
    $this->seed(DatabaseSeeder::class);
    DB::table('beds')->whereNotNull('occupied_by_admission_id')->limit(1)->update(['occupied_by_admission_id' => null]);

    $this->artisan('restore:verify')
        ->expectsOutputToContain('every admitted patient holds exactly one bed (1 broken)')
        ->assertFailed();
});

it('fails when the audit chain was altered', function () {
    $this->seed(DatabaseSeeder::class);
    expect(AuditLog::query()->count())->toBeGreaterThan(0);
    DB::table('audit_logs')->where('id', DB::table('audit_logs')->min('id'))->update(['action' => 'tampered.action']);

    $this->artisan('restore:verify')->expectsOutputToContain('Audit chain BROKEN')->assertFailed();
});

it('refuses an unsafe database name', function () {
    $this->artisan('restore:verify', ['--database' => 'x; DROP DATABASE y'])->assertExitCode(2);
});
