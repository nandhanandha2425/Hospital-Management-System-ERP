<?php

use App\Models\AuditLog;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;

if (! function_exists('audit')) {
    /**
     * audit() returns the logger; audit('patient.viewed', $patient) records directly.
     *
     * @param  Model|array{0: string, 1: int|string|null}|null  $entity
     * @param  array<string, mixed>  $metadata
     */
    function audit(?string $action = null, Model|array|null $entity = null, ?string $reason = null, array $metadata = []): AuditLogger|AuditLog
    {
        $logger = app(AuditLogger::class);

        return $action === null ? $logger : $logger->record($action, $entity, $reason, $metadata);
    }
}
