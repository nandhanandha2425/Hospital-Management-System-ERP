<?php

namespace App\Services\Auth;

use App\Models\User;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP (RFC 6238) two-factor authentication for doctor, billing and admin accounts.
 *
 * - The secret is encrypted at rest (User cast) and never leaves the server after enrolment.
 * - A code is accepted once: `two_factor_last_step` rejects replay inside the time window.
 * - Recovery codes are stored as hashes and consumed on use. They are shown once.
 */
class TwoFactorService
{
    public const RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly Google2FA $google2fa) {}

    /** Whether enforcement applies. Always true in production, whatever the config says. */
    public static function enforced(): bool
    {
        return app()->isProduction() || (bool) config('hms.enforce_two_factor', true);
    }

    /** Start (or restart) enrolment: a fresh unconfirmed secret. Returns the secret. */
    public function beginEnrolment(User $user): string
    {
        $secret = $this->google2fa->generateSecretKey(32);

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();

        return $secret;
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('hms.two_factor_issuer', 'Hospital ERP'), $user->email, $secret);
    }

    /** Inline SVG of the QR code (pure PHP, no image extension needed). */
    public function qrSvg(string $otpauthUrl): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::M,
            'addQuietzone' => true,
            'outputBase64' => false,
            'svgPreserveAspectRatio' => 'xMidYMid meet',
        ]);

        return (new QRCode($options))->render($otpauthUrl);
    }

    /**
     * Confirm enrolment with a first valid code. Returns the plain recovery codes (shown once)
     * or null when the code is wrong.
     *
     * @return list<string>|null
     */
    public function confirmEnrolment(User $user, string $code): ?array
    {
        if ($user->two_factor_secret === null || $user->hasTwoFactorEnabled()) {
            return null;
        }

        if (! $this->acceptCode($user, $code)) {
            return null;
        }

        $plain = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => array_map(fn (string $c) => Hash::make($c), $plain),
        ])->save();

        return $plain;
    }

    /** Verify a login code (single use inside its time window). */
    public function verify(User $user, string $code): bool
    {
        return $user->hasTwoFactorEnabled() && $this->acceptCode($user, $code);
    }

    /** Consume a recovery code. Returns true when it matched (and is now spent). */
    public function useRecoveryCode(User $user, string $code): bool
    {
        if (! $user->hasTwoFactorEnabled()) {
            return false;
        }

        $normalised = $this->normaliseRecoveryCode($code);
        $hashes = $user->two_factor_recovery_codes ?? [];

        foreach ($hashes as $i => $hash) {
            if (Hash::check($normalised, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public function recoveryCodesLeft(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /** Remove enrolment (admin reset after a lost device). The user must enrol again. */
    public function reset(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    private function acceptCode(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        // verifyKeyNewer returns the matched time step, or false. Steps at or below the
        // last accepted one are rejected, so a code cannot be replayed.
        $step = $this->google2fa->verifyKeyNewer((string) $user->two_factor_secret, $code, $user->two_factor_last_step, 1);

        if ($step === false) {
            return false;
        }

        $user->forceFill(['two_factor_last_step' => (int) $step])->save();

        return true;
    }

    /** @return list<string> Codes like "ab3de-9fk2m". */
    private function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
        }

        return $codes;
    }

    private function normaliseRecoveryCode(string $code): string
    {
        return Str::lower(trim($code));
    }
}
