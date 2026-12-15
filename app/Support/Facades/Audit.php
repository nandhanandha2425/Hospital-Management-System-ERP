<?php

namespace App\Support\Facades;

use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \App\Models\AuditLog record(string $action, \Illuminate\Database\Eloquent\Model|array|null $entity = null, ?string $reason = null, array $metadata = [], ?int $userId = null)
 * @method static string hashIdentifier(string $value)
 *
 * @see AuditLogger
 */
final class Audit extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AuditLogger::class;
    }
}
