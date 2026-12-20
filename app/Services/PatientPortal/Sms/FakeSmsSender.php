<?php

namespace App\Services\PatientPortal\Sms;

use App\Services\Patients\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Local and test stand-in for an SMS provider: nothing leaves the machine.
 *
 * Messages are appended to storage/app/private/fake-sms/outbox.jsonl (never to
 * the application log) with the mobile number masked, and the newest 50 are
 * kept. A developer reads them at /dev/sms. Refused in production by
 * PatientPortalServiceProvider.
 */
final class FakeSmsSender implements SmsSender
{
    public const PATH = 'fake-sms/outbox.jsonl';

    private const KEEP = 50;

    public function isAvailable(): bool
    {
        return true;
    }

    public function send(string $mobile, string $message): void
    {
        $lines = $this->lines();
        $lines[] = (string) json_encode([
            'sent_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'to' => MobileNumber::mask($mobile),
            'message' => $message,
        ]);

        $this->disk()->put(self::PATH, implode("\n", array_slice($lines, -self::KEEP))."\n");
    }

    /**
     * Newest first.
     *
     * @return list<array{sent_at: string, to: string, message: string}>
     */
    public function messages(): array
    {
        $messages = [];
        foreach (array_reverse($this->lines()) as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && isset($row['sent_at'], $row['to'], $row['message'])) {
                $messages[] = ['sent_at' => (string) $row['sent_at'], 'to' => (string) $row['to'], 'message' => (string) $row['message']];
            }
        }

        return $messages;
    }

    /** The newest message sent to a mobile number (tests and the local outbox page). */
    public function latestFor(string $mobile): ?string
    {
        $masked = MobileNumber::mask($mobile);
        foreach ($this->messages() as $message) {
            if ($message['to'] === $masked) {
                return $message['message'];
            }
        }

        return null;
    }

    public function clear(): void
    {
        $this->disk()->delete(self::PATH);
    }

    /** @return list<string> */
    private function lines(): array
    {
        $raw = $this->disk()->exists(self::PATH) ? (string) $this->disk()->get(self::PATH) : '';

        return array_values(array_filter(explode("\n", $raw), fn (string $l) => trim($l) !== ''));
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
