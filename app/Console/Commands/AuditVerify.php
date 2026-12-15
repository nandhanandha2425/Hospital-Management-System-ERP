<?php

namespace App\Console\Commands;

use App\Services\Audit\AuditChainVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class AuditVerify extends Command
{
    protected $signature = 'audit:verify {--connection= : Database connection (defaults to audit.connection)}';

    protected $description = 'Walk the audit_logs hash chain and fail on the first tampered row';

    public function handle(AuditChainVerifier $verifier): int
    {
        $result = $verifier->verify($this->option('connection'));

        if ($result['ok']) {
            $this->info("Audit chain OK: {$result['checked']} rows verified. Head hash: {$result['head_hash']}");

            return self::SUCCESS;
        }

        $id = $result['broken_id'] ?? 'n/a';
        $this->error("Audit chain BROKEN at row id {$id}: {$result['problem']}");
        $this->line("Last good hash: {$result['head_hash']}");

        Log::critical('Audit chain verification failed', [
            'audit_log_id' => $result['broken_id'],
            'problem' => $result['problem'],
        ]);

        return self::FAILURE;
    }
}
