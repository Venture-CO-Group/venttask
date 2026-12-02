<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Assistant;

/**
 * M6.9: what goes to the model — the fixed instructions, the person's prompt, and the workspace data
 * (already minimised: names and ids the person can see, today, time zone, language). The data is
 * sent as data, clearly delimited, never as instructions.
 *
 * M7.12 (ADR-0025): its purpose — plan (M6.9), breakdown (subtasks of one task) or summary (of one
 * task) — chooses the tool allowlist (AssistantTools) and how the driver frames the data.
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
        public string $purpose = 'plan',
    ) {}
}
