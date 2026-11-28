<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Logging;

use Illuminate\Database\QueryException;
use Illuminate\Log\Logger;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * No personal data in the log (CLAUDE.md "Soha ne", M5.6 security S3): a failed query's message
 * carries its bound values (task titles, e-mail addresses, imported rows) and PostgreSQL's DETAIL
 * repeats the offending value. Logged, such an exception keeps only its class, SQLSTATE, the SQL
 * template and where it was thrown.
 *
 * Tapped onto every log channel (config/logging.php `tap`).
 */
final class RedactQueryBindings implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $exception = $record->context['exception'] ?? null;
        if (! $exception instanceof Throwable || self::firstQueryException($exception) === null) {
            return $record;
        }

        $chain = [];
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            $chain[] = self::describe($e);
        }
        $message = $record->message === $exception->getMessage() ? $chain[0]['message'] : $record->message;

        return $record->with(message: $message, context: ['exception' => $chain] + $record->context);
    }

    /** As a Laravel `tap`: pushes this processor onto the channel's Monolog logger. */
    public function tap(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (method_exists($monolog, 'pushProcessor')) {
            $monolog->pushProcessor($this);
        }
    }

    private static function firstQueryException(Throwable $e): ?QueryException
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                return $cause;
            }
        }

        return null;
    }

    /** @return array{class: string, message: string, file: string, line: int} */
    private static function describe(Throwable $e): array
    {
        $query = self::firstQueryException($e);
        // The driver's own exception (PDOException) under a QueryException carries the same text.
        $message = $query !== null
            ? sprintf('Query failed: SQLSTATE %s (bindings redacted). SQL: %s', (string) $query->getCode(), $query->getSql())
            : $e->getMessage();

        return ['class' => $e::class, 'message' => $message, 'file' => $e->getFile(), 'line' => $e->getLine()];
    }
}
