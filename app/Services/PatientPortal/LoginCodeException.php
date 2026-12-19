<?php

namespace App\Services\PatientPortal;

use RuntimeException;

/**
 * A sign-in code could not be sent or was not accepted. The message is shown to
 * the patient as is: plain words, never the mobile number or the code.
 */
final class LoginCodeException extends RuntimeException
{
    public const WRONG = 'wrong';

    public const EXPIRED = 'expired';

    public const LOCKED = 'locked';

    public const NO_CODE = 'no_code';

    public const WAIT = 'wait';

    public const TOO_MANY = 'too_many';

    public const SMS_UNAVAILABLE = 'sms_unavailable';

    public function __construct(string $message, public readonly string $reason, public readonly int $retryAfterSeconds = 0)
    {
        parent::__construct($message);
    }

    public static function wrong(int $triesLeft): self
    {
        return new self(
            $triesLeft === 1
                ? 'That code is not right. You have 1 more try.'
                : "That code is not right. You have {$triesLeft} more tries.",
            self::WRONG,
        );
    }

    public static function expired(): self
    {
        return new self('This code has expired. Tap "Send a new code" to get another one.', self::EXPIRED);
    }

    public static function locked(): self
    {
        return new self('Too many wrong tries. Tap "Send a new code" to get another one.', self::LOCKED);
    }

    public static function noCode(): self
    {
        return new self('Please ask for a new code.', self::NO_CODE);
    }

    public static function wait(int $seconds): self
    {
        return new self("Please wait {$seconds} seconds before asking for another code.", self::WAIT, $seconds);
    }

    public static function tooMany(int $seconds): self
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return new self("Too many codes were requested. Please try again in {$minutes} minutes, or call us for help.", self::TOO_MANY, $seconds);
    }

    public static function smsUnavailable(): self
    {
        return new self('Online sign-in is not available right now. Please call or visit Reception to book.', self::SMS_UNAVAILABLE);
    }
}
