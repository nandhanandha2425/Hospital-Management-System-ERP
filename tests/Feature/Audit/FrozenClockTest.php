<?php

use App\Models\AuditLog;
use Carbon\Carbon;

// Regression: on MySQL an UPDATE that does not change the value reports 0 affected rows.
// Two audit writes in the same instant must still chain correctly, never "lose" the head.
it('chains consecutive entries written at the identical instant', function () {
    Carbon::setTestNow('2026-12-15 10:00:00.123456');

    $first = audit('auth.login');
    $second = audit('auth.logout');
    $third = audit('auth.login');

    expect($second->prev_hash)->toBe($first->hash)
        ->and($third->prev_hash)->toBe($second->hash)
        ->and(AuditLog::query()->count())->toBe(3);

    Carbon::setTestNow();
});
