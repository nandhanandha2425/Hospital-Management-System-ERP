<?php

namespace App\Logging;

use Illuminate\Log\Logger;

/**
 * Log channel "tap" that installs RedactSensitiveData. Taps work for every
 * Laravel log driver (single, daily, syslog, monolog...), unlike the
 * `processors` key which only the monolog driver reads.
 */
final class UseRedaction
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(new RedactSensitiveData);
    }
}
