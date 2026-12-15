<?php

namespace App\Services\Scheduling;

use RuntimeException;

/**
 * A scheduling rule was broken. The message is safe to show to staff (it never
 * contains patient data). `$field` is the request field to attach it to and
 * `$status` the HTTP status for JSON clients (409 for slot conflicts, else 422).
 */
class SchedulingException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'slot_start', public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public static function conflict(string $message = 'That slot was just taken. Please choose another slot.'): self
    {
        return new self($message, 'slot_start', 409);
    }
}
