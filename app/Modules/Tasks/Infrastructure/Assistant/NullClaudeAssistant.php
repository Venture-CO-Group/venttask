<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure\Assistant;

use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Assistant\AssistantReply;
use App\Modules\Tasks\Domain\Assistant\AssistantRequest;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;

/** M6.9: no model yet (CLAUDE_LIVE off or no key — HUMAN-QUEUE H44): the assistant says it is not set up. */
final class NullClaudeAssistant implements ClaudeAssistant
{
    public function available(): bool
    {
        return false;
    }

    public function plan(AssistantRequest $request): AssistantReply
    {
        throw AssistantRefused::unavailable();
    }
}
