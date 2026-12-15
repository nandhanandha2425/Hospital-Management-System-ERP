<?php

namespace App\Logging;

use App\Support\SensitiveData;
use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use ReflectionProperty;
use Throwable;

/**
 * Monolog processor that keeps patient data and credentials out of logs.
 *
 * - context/extra values under keys like name, mobile, email, dob, notes,
 *   password, token... are replaced with [REDACTED];
 * - emails, Indian mobile numbers and 12-digit Aadhaar-like numbers are
 *   masked in the message and in every other string value;
 * - exceptions in context get their message masked, and database query
 *   exceptions lose their bound values (which may be patient data).
 */
final class RedactSensitiveData implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $message = $record->message;

        foreach ($record->context as $value) {
            if ($value instanceof Throwable) {
                $original = $value->getMessage();
                self::scrubThrowable($value);

                // The exception handler logs $e->getMessage() as the message
                // before processors run, so replace that copy too.
                if ($message === $original) {
                    $message = $value->getMessage();
                }
            }
        }

        return $record->with(
            message: SensitiveData::maskText($message),
            context: SensitiveData::scrub($record->context),
            extra: SensitiveData::scrub($record->extra),
        );
    }

    /**
     * Rewrites the message of the exception chain in place. Only the text is
     * changed; class, code, file, line and trace are kept for debugging.
     */
    public static function scrubThrowable(Throwable $e): void
    {
        for ($depth = 0; $e !== null && $depth < 10; $e = $e->getPrevious(), $depth++) {
            $message = $e->getMessage();

            if ($e instanceof QueryException) {
                $message = sprintf(
                    '%s (Connection: %s, SQL: %s)',
                    self::stripLiterals($e->getPrevious()?->getMessage() ?? 'Query failed'),
                    $e->getConnectionName(),
                    $e->getSql(), // placeholders only, never bindings
                );
            }

            $masked = SensitiveData::maskText(self::stripLiterals($message));

            if ($masked !== $e->getMessage()) {
                $property = new ReflectionProperty($e instanceof \Exception ? \Exception::class : \Error::class, 'message');
                $property->setValue($e, $masked);
            }
        }
    }

    /** MySQL echoes offending values ("Duplicate entry 'Ravi-1990' for key ..."). */
    private static function stripLiterals(string $message): string
    {
        return (string) preg_replace("/(Duplicate entry|Incorrect \\w+ value:?|for value) '[^']*'/i", "$1 '[REDACTED]'", $message);
    }
}
