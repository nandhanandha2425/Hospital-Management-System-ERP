<?php

namespace App\Services\PatientPortal;

use App\Models\PatientLoginCode;
use App\Services\Audit\AuditLogger;
use App\Services\PatientPortal\Sms\SmsSender;
use App\Services\PatientPortal\Sms\SmsUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One-time sign-in codes for the patient portal.
 *
 * - 6 digits, valid `code_ttl_minutes`, at most `code_max_attempts` guesses.
 *   Each guess first claims an attempt with one atomic UPDATE, so parallel
 *   guesses can never exceed the limit.
 * - Only an HMAC of (mobile, code) keyed with the app key is stored.
 * - A new code replaces the previous one. Sending is limited per mobile
 *   (a short wait between codes and a per-hour cap) and per IP address.
 * - Audit rows carry a salted hash of the mobile number, never the number.
 */
final class LoginCodeService
{
    public function __construct(
        private readonly SmsSender $sms,
        private readonly AuditLogger $audit,
    ) {}

    public function smsAvailable(): bool
    {
        return $this->sms->isAvailable();
    }

    /**
     * @param  string  $mobile  normalised 10-digit mobile
     *
     * @throws LoginCodeException
     */
    public function send(string $mobile, ?string $ip): void
    {
        if (! $this->sms->isAvailable()) {
            throw LoginCodeException::smsUnavailable();
        }

        $now = CarbonImmutable::now();
        $ipKey = 'patient-portal-code-ip:'.hash('sha256', (string) $ip);
        if (RateLimiter::tooManyAttempts($ipKey, max(1, (int) config('hms.patient_portal.codes_per_ip_per_hour', 20)))) {
            throw LoginCodeException::tooMany(RateLimiter::availableIn($ipKey));
        }

        $latest = PatientLoginCode::query()->where('mobile', $mobile)->latest('id')->first();
        $resendAfter = (int) config('hms.patient_portal.code_resend_seconds', 60);
        if ($latest !== null && $latest->created_at->addSeconds($resendAfter) > $now) {
            throw LoginCodeException::wait(max(1, (int) ceil($now->diffInSeconds($latest->created_at->addSeconds($resendAfter)))));
        }

        $sentLastHour = PatientLoginCode::query()->where('mobile', $mobile)->where('created_at', '>', $now->subHour())->count();
        if ($sentLastHour >= max(1, (int) config('hms.patient_portal.codes_per_hour', 5))) {
            $oldest = PatientLoginCode::query()->where('mobile', $mobile)->where('created_at', '>', $now->subHour())->min('created_at');
            $retry = $oldest !== null ? (int) ceil($now->diffInSeconds(CarbonImmutable::parse($oldest)->addHour())) : 3600;

            throw LoginCodeException::tooMany(max(60, $retry));
        }

        RateLimiter::hit($ipKey, 3600);
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        $row = DB::transaction(function () use ($mobile, $code, $now): PatientLoginCode {
            PatientLoginCode::query()->where('mobile', $mobile)->whereNull('consumed_at')->update(['consumed_at' => $now]);

            return PatientLoginCode::query()->create([
                'mobile' => $mobile,
                'code_hash' => $this->hash($mobile, $code),
                'expires_at' => $now->addMinutes(self::ttlMinutes()),
                'attempts' => 0,
            ]);
        });

        try {
            $this->sms->send($mobile, self::message($code));
        } catch (SmsUnavailable) {
            $row->forceFill(['consumed_at' => $now])->save();
            throw LoginCodeException::smsUnavailable();
        }

        $this->audit->record('patient_portal.code_sent', metadata: ['mobile_hash' => $this->audit->hashIdentifier($mobile)]);
    }

    /**
     * Accept the code or throw. A code works once.
     *
     * @throws LoginCodeException
     */
    public function verify(string $mobile, string $code): void
    {
        $now = CarbonImmutable::now();
        $max = self::maxAttempts();
        $row = PatientLoginCode::query()->where('mobile', $mobile)->whereNull('consumed_at')->latest('id')->first();

        if ($row === null) {
            throw LoginCodeException::noCode();
        }

        if ($row->expires_at <= $now) {
            $this->fail($mobile, LoginCodeException::EXPIRED);
            throw LoginCodeException::expired();
        }

        // Claim one guess atomically before comparing.
        $claimed = PatientLoginCode::query()
            ->whereKey($row->id)
            ->whereNull('consumed_at')
            ->where('attempts', '<', $max)
            ->update(['attempts' => DB::raw('attempts + 1')]);

        if ($claimed !== 1) {
            $this->fail($mobile, LoginCodeException::LOCKED);
            throw LoginCodeException::locked();
        }

        $digits = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($digits) !== 6 || ! hash_equals($row->code_hash, $this->hash($mobile, $digits))) {
            $used = (int) PatientLoginCode::query()->whereKey($row->id)->value('attempts');
            $left = $max - $used;
            $this->fail($mobile, $left > 0 ? LoginCodeException::WRONG : LoginCodeException::LOCKED);

            throw $left > 0 ? LoginCodeException::wrong($left) : LoginCodeException::locked();
        }

        $consumed = PatientLoginCode::query()->whereKey($row->id)->whereNull('consumed_at')->update(['consumed_at' => $now]);
        if ($consumed !== 1) {
            throw LoginCodeException::noCode();
        }
    }

    public static function ttlMinutes(): int
    {
        return max(1, (int) config('hms.patient_portal.code_ttl_minutes', 10));
    }

    public static function maxAttempts(): int
    {
        return max(1, (int) config('hms.patient_portal.code_max_attempts', 5));
    }

    /** The SMS text. A real Indian provider needs this exact wording registered as a DLT template. */
    public static function message(string $code): string
    {
        return sprintf(
            '%s is your sign-in code for the %s patient portal. It expires in %d minutes. Do not share it with anyone.',
            $code,
            (string) config('app.name'),
            self::ttlMinutes(),
        );
    }

    private function fail(string $mobile, string $reason): void
    {
        $this->audit->record('patient_portal.code_failed', metadata: [
            'mobile_hash' => $this->audit->hashIdentifier($mobile),
            'failure' => $reason,
        ]);
    }

    private function hash(string $mobile, string $code): string
    {
        return hash_hmac('sha256', $mobile.'|'.$code, (string) config('app.key'));
    }
}
