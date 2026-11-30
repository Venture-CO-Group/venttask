<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Assistant\AssistantReply;
use App\Modules\Tasks\Domain\Assistant\AssistantRequest;

/**
 * M6.9 (ADR-0016): the model behind "Ask ventTask". Server-side only; the browser never talks to a
 * model or sees a key. It returns proposed tool calls — a plan — and writes nothing. The Null driver
 * (default) is not available; the live driver calls the Claude Messages API only with CLAUDE_LIVE on
 * (a human step, HUMAN-QUEUE H44).
 */
interface ClaudeAssistant
{
    public function available(): bool;

    /** @throws AssistantRefused */
    public function plan(AssistantRequest $request): AssistantReply;
}
