<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Secrets that live in a URL path never reach a log line (M6.6 forms, M6.8 calendar feeds, M7.9 public boards): should an
 * exception message or a context value carry /f/{token}, /b/{token}, /ics/u/{token}.ics or an invitation link
 * (/invite/{token}, /join/{token}; M8.0), the token is replaced.
 * The app never logs these paths itself; this is the net under it.
 */
final class RedactSecretPaths implements ProcessorInterface
{
    private const PATTERN = '#/(f|b|ics/u|invite|join)/[A-Za-z0-9_-]{20,}#';

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = $record->context;
        array_walk_recursive($context, function (mixed &$value): void {
            if (is_string($value)) {
                $value = self::redact($value);
            }
        });

        return $record->with(message: self::redact($record->message), context: $context);
    }

    public static function redact(string $text): string
    {
        return preg_replace(self::PATTERN, '/$1/[redacted]', $text) ?? $text;
    }
}
