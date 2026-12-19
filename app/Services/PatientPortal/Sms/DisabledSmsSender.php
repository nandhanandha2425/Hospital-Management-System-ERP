<?php

namespace App\Services\PatientPortal\Sms;

/** Used when no SMS provider is configured (the production default until one is connected). */
final class DisabledSmsSender implements SmsSender
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function send(string $mobile, string $message): void
    {
        throw new SmsUnavailable('SMS sending is not configured.');
    }
}
