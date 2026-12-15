<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Writes one UTC day of audit rows, exactly as stored (so hashes can be
 * re-verified off-site), to storage/app/audit-exports/audit-YYYY-MM-DD.jsonl.gz.
 */
final class AuditExport extends Command
{
    protected $signature = 'audit:export
        {date? : UTC day to export, YYYY-MM-DD (default: yesterday)}
        {--connection= : Database connection (defaults to audit.connection)}';

    protected $description = 'Export one day of audit_logs as gzipped JSONL for off-site copy';

    public function handle(): int
    {
        try {
            $day = $this->argument('date')
                ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->argument('date'), 'UTC')
                : CarbonImmutable::yesterday('UTC');
        } catch (Throwable) {
            $day = false;
        }

        if (! $day || $day->format('Y-m-d') !== ($this->argument('date') ?? $day->format('Y-m-d'))) {
            $this->error('Date must be YYYY-MM-DD.');

            return self::INVALID;
        }

        $dir = (string) config('audit.export_path');

        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create {$dir}");
        }

        $path = $dir.DIRECTORY_SEPARATOR.'audit-'.$day->format('Y-m-d').'.jsonl.gz';
        $tmp = $path.'.tmp';
        $gz = gzopen($tmp, 'wb9');

        if ($gz === false) {
            throw new RuntimeException("Cannot write {$tmp}");
        }

        $count = 0;
        $rows = DB::connection($this->option('connection') ?? config('audit.connection'))
            ->table('audit_logs')
            ->where('occurred_at', '>=', $day->format('Y-m-d 00:00:00.000000'))
            ->where('occurred_at', '<', $day->addDay()->format('Y-m-d 00:00:00.000000'))
            ->orderBy('id')
            ->lazyById(1000, 'id');

        foreach ($rows as $row) {
            $row = (array) $row;
            $row['id'] = (int) $row['id'];
            gzwrite($gz, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
            $count++;
        }

        gzclose($gz);
        rename($tmp, $path);

        $this->info("Exported {$count} audit rows to {$path} (sha256 ".hash_file('sha256', $path).')');

        return self::SUCCESS;
    }
}
