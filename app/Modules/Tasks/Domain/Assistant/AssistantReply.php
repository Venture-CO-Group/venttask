<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Assistant;

/**
 * M6.9: what the model proposed — its tool calls in order (name + raw input, not yet trusted) — and
 * what it cost. Free text the model writes is never used.
 */
final readonly class AssistantReply
{
    /** @param  list<array{name: string, input: mixed}>  $calls */
    public function __construct(
        public array $calls,
        public int $inputTokens,
        public int $outputTokens,
        public string $model,
    ) {}
}
