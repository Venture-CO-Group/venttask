<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Assistant;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** M6.9: why the assistant did not answer, or a plan was not applied. Never carries content. */
final class AssistantRefused extends HttpException implements HasErrorCode
{
    /** @param  array<string, string>  $headers */
    private function __construct(int $status, private readonly string $failure, string $message, array $headers = [])
    {
        parent::__construct($status, $message, null, $headers);
    }

    /** The workspace's owner or admin has not turned the assistant on (it is off by default). */
    public static function disabled(): self
    {
        return new self(403, 'ai_disabled', 'The AI assistant is turned off for this workspace.');
    }

    /** Null driver or no API key yet (HUMAN-QUEUE H44). */
    public static function unavailable(): self
    {
        return new self(503, 'ai_unavailable', 'The AI assistant is not set up on this server yet.');
    }

    /** The workspace's monthly request quota is used up. */
    public static function quota(): self
    {
        return new self(429, 'ai_quota_exceeded', 'This workspace has used its AI requests for this month.');
    }

    /**
     * Extra 7 (owner, 2026-11-30): the workspace's daily request quota is used up — it resets at the
     * next UTC midnight (Retry-After, in seconds).
     */
    public static function dailyQuota(int $retryAfter): self
    {
        return new self(429, 'ai_daily_quota', 'This workspace has used its AI requests for today; the limit resets at midnight UTC.', ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    /** Too many requests from this person or this workspace right now. */
    public static function rateLimited(int $retryAfter): self
    {
        return new self(429, 'ai_rate_limited', 'Too many AI requests; try again shortly.', ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    /** Every live slot is taken, or the workspace's quota is being reserved right now: try again soon. */
    public static function busy(int $retryAfter): self
    {
        return new self(429, 'ai_busy', 'The AI assistant is busy; try again shortly.', ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    /** More than the allowed number of changes in one plan: the whole plan is refused. */
    public static function tooLarge(int $max): self
    {
        return new self(422, 'ai_plan_too_large', "A plan may hold at most {$max} changes.");
    }

    /** The model declined, failed or answered with nothing usable. */
    public static function failed(): self
    {
        return new self(502, 'ai_failed', 'The AI assistant could not make a plan.');
    }

    /** Apply got a plan other than the one shown, a line that is not applicable, or a stale request. */
    public static function planMismatch(): self
    {
        return new self(422, 'ai_plan_invalid', 'This plan cannot be applied.');
    }

    public function errorCode(): string
    {
        return $this->failure;
    }
}
