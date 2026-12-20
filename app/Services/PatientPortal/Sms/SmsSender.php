<?php

namespace App\Services\PatientPortal\Sms;

/**
 * Sends the patient portal's one-time sign-in codes.
 *
 * Drivers: `fake` (local, testing and staging: writes to a file, never sends),
 * `disabled` (no SMS). A real provider is another implementation of this
 * interface, bound in PatientPortalServiceProvider. In India it must use a
 * DLT-registered sender ID and the approved OTP template.
 */
interface SmsSender
{
    /** False when no SMS can be sent (online sign-in is then unavailable). */
    public function isAvailable(): bool;

    /**
     * @param  string  $mobile  normalised 10-digit Indian mobile number
     *
     * @throws SmsUnavailable when the message could not be handed to the provider
     */
    public function send(string $mobile, string $message): void;
}
