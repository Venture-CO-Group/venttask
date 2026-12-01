<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** M6.4 T5: the rules of time entries and the stopwatch that are not field validation (stable codes). */
final class TimeRules extends HttpException implements HasErrorCode
{
    /** The longest manual entry: one day. A timer may run longer (it is stopped when it is stopped). */
    public const MAX_MANUAL_MINUTES = 1440;

    private function __construct(int $status, string $message, private readonly string $errorCode)
    {
        parent::__construct($status, $message);
    }

    /**
     * 409: the person's one timer runs in another workspace. Nothing about it is said — not the
     * workspace, not the task (it may be one this workspace must not know of); the client offers
     * "stop it", which goes through the person's own scope (POST /api/v1/me/timer/stop).
     */
    public static function runningElsewhere(): self
    {
        return new self(409, 'A timer is running elsewhere.', 'timer_running_elsewhere');
    }

    public static function stillRunning(): self
    {
        return new self(422, 'A running timer has no duration yet; stop it first.', 'timer_running');
    }

    public static function badRange(): self
    {
        return new self(422, 'The end is before the start.', 'time_range_invalid');
    }

    public static function tooLong(): self
    {
        return new self(422, 'One entry is at most a day.', 'time_too_long');
    }

    /** M6.10 (dev note 1 of 155:26242): no time on a day that has not come yet (the author's own calendar). */
    public static function futureDate(): self
    {
        return new self(422, "Can't log time on a future day.", 'future_date');
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
