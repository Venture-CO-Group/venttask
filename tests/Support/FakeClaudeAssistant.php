<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Assistant\AssistantReply;
use App\Modules\Tasks\Domain\Assistant\AssistantRequest;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use Closure;

/**
 * Tests (and the e2e stack's fake): the model as recorded plans. Each plan() answers with the next
 * recorded list of tool calls (a closure gets the request, so a plan can use ids from the context
 * the server built) and remembers every request it was given — what would have gone to Claude.
 */
final class FakeClaudeAssistant implements ClaudeAssistant
{
    public bool $available = true;

    /** @var list<AssistantRequest> */
    public array $requests = [];

    /** @var list<list<array{name: string, input: mixed}>|Closure(AssistantRequest): list<array{name: string, input: mixed}>> */
    private array $plans = [];

    /** @param  list<array{name: string, input: mixed}>|Closure(AssistantRequest): list<array{name: string, input: mixed}>  $calls */
    public function willPlan(array|Closure $calls): self
    {
        $this->plans[] = $calls;

        return $this;
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function plan(AssistantRequest $request): AssistantReply
    {
        if (! $this->available) {
            throw AssistantRefused::unavailable();
        }
        $this->requests[] = $request;
        $plan = array_shift($this->plans) ?? [];
        $calls = $plan instanceof Closure ? $plan($request) : $plan;

        return new AssistantReply($calls, 1200, 300, 'fake-claude');
    }
}
