<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Assistant;

/**
 * M6.9: what goes to the model — the fixed instructions, the person's prompt, and the workspace data
 * (already minimised: names and ids the person can see, today, time zone, language). The data is
 * sent as data, clearly delimited, never as instructions.
 */
final readonly class AssistantRequest
{
    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $tools
     */
    public function __construct(
        public string $system,
        public string $prompt,
        public array $context,
        public array $tools,
        public int $maxCalls,
    ) {}
}
