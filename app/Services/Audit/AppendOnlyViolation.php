<?php

namespace App\Services\Audit;

use LogicException;

/** Thrown on any attempt to update, delete or truncate audit rows via Eloquent. */
final class AppendOnlyViolation extends LogicException
{
    public static function for(string $operation): self
    {
        return new self("audit_logs is append-only: {$operation} is not allowed. Use audit()->record().");
    }
}
