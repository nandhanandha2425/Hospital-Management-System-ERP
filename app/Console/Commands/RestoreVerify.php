<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only check that a restored database holds patient, visit, admission and billing
 * records and that they are still linked to each other. Prints counts only, never row
 * data, so the output is safe to paste into a ticket.
 *
 *   php artisan restore:verify --database=hms_restore_test --expect-data
 *
 * Run it against the scratch database a backup was restored into (docs/backup-and-restore.md).
 * It never writes. `--database` names a database on the connection the app is configured with.
 */
final class RestoreVerify extends Command
{
    protected $signature = 'restore:verify
        {--database= : Database to check (default: the configured one)}
        {--expect-data : Also fail when patients, visits, admissions, invoices or payments are missing}';

    protected $description = 'Check that a restored database has patient, visit, admission and billing records, linked, and an intact audit chain (read-only)';

    /** Tables whose row counts are shown. */
    private const COUNTED = [
        'branches', 'users', 'patients', 'encounters', 'vitals', 'consultations', 'prescriptions', 'lab_orders',
        'wards', 'beds', 'admissions', 'admission_events', 'invoices', 'invoice_items', 'payments', 'refunds', 'audit_logs',
    ];

    /** Tables that must hold rows when --expect-data is given. */
    private const EXPECTED = ['patients', 'encounters', 'admissions', 'admission_events', 'invoices', 'payments'];

    /**
     * Link checks: each counts rows that should not exist. [label, SQL counting the broken rows].
     * `c` is a child row, `p` its parent.
     */
    private const LINKS = [
        ['every visit belongs to a patient', 'select count(*) from encounters c left join patients p on p.id = c.patient_id where p.id is null'],
        ['every admission belongs to a patient', 'select count(*) from admissions c left join patients p on p.id = c.patient_id where p.id is null'],
        ['every admission has an admitted entry in its history', "select count(*) from admissions c where not exists (select 1 from admission_events e where e.admission_id = c.id and e.type = 'admitted')"],
        ['every history entry belongs to an admission', 'select count(*) from admission_events c left join admissions p on p.id = c.admission_id where p.id is null'],
        ['every admitted patient holds exactly one bed', "select count(*) from admissions c where c.status = 'admitted' and (select count(*) from beds b where b.occupied_by_admission_id = c.id) <> 1"],
        ['every occupied bed holds an admitted patient', "select count(*) from beds b left join admissions a on a.id = b.occupied_by_admission_id where b.occupied_by_admission_id is not null and (a.id is null or a.status <> 'admitted')"],
        ['every invoice belongs to a patient', 'select count(*) from invoices c left join patients p on p.id = c.patient_id where p.id is null'],
        ['an invoice for a visit is for the visit\'s own patient', 'select count(*) from invoices c join encounters e on e.id = c.encounter_id where e.patient_id <> c.patient_id'],
        ['every invoice line belongs to an invoice', 'select count(*) from invoice_items c left join invoices p on p.id = c.invoice_id where p.id is null'],
        ['every payment belongs to an invoice', 'select count(*) from payments c left join invoices p on p.id = c.invoice_id where p.id is null'],
        ['every refund belongs to a payment of the same invoice', 'select count(*) from refunds c left join payments p on p.id = c.payment_id where p.id is null or p.invoice_id <> c.invoice_id'],
        ['payments, refunds and invoices agree on the branch', 'select count(*) from payments c join invoices p on p.id = c.invoice_id where p.branch_id <> c.branch_id'],
    ];

    public function handle(): int
    {
        $name = (string) ($this->option('database') ?: '');
        if ($name !== '') {
            if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
                $this->error('The database name may contain only letters, digits and underscores.');

                return self::INVALID;
            }
            $connection = (string) config('database.default');
            config(["database.connections.{$connection}.database" => $name]);
            DB::purge($connection);
        }

        try {
            $database = (string) DB::connection()->getDatabaseName();
            $this->line("Checking database '{$database}' (read-only)");
            $missing = array_values(array_filter(self::COUNTED, fn (string $t) => ! Schema::hasTable($t)));
        } catch (Throwable $e) {
            $this->error('Cannot read the database: '.class_basename($e));

            return self::FAILURE;
        }

        if ($missing !== []) {
            $this->error('Tables missing from the restored database: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $failed = false;

        $this->newLine();
        $this->line('Records');
        $counts = [];
        foreach (self::COUNTED as $table) {
            $counts[$table] = DB::table($table)->count();
            $this->line(sprintf('  %-18s %d', $table, $counts[$table]));
        }

        if ($this->option('expect-data')) {
            foreach (self::EXPECTED as $table) {
                if ($counts[$table] === 0) {
                    $this->error("  MISSING: {$table} is empty, but data was expected.");
                    $failed = true;
                }
            }
        }

        $this->newLine();
        $this->line('Links (rows that should not exist)');
        foreach (self::LINKS as [$label, $sql]) {
            $broken = (int) (DB::selectOne($sql)->{'count(*)'} ?? 0);
            $this->line(sprintf('  %-4s %s%s', $broken === 0 ? 'ok' : 'FAIL', $label, $broken === 0 ? '' : " ({$broken} broken)"));
            $failed = $failed || $broken !== 0;
        }

        $this->newLine();
        $this->line('Audit trail');
        $exit = Artisan::call('audit:verify');
        $this->line('  '.($exit === 0 ? 'ok   ' : 'FAIL ').trim(Artisan::output()));
        $failed = $failed || $exit !== 0;

        $this->newLine();
        if ($failed) {
            $this->error('RESTORE CHECK FAILED. Do not use this restore until the problems above are understood.');

            return self::FAILURE;
        }
        $this->info('Restore check passed: records are present and linked, and the audit chain is intact.');

        return self::SUCCESS;
    }
}
