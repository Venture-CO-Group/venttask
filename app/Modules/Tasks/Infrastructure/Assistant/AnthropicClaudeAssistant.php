<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure\Assistant;

use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Assistant\AssistantReply;
use App\Modules\Tasks\Domain\Assistant\AssistantRequest;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * M6.9 (ADR-0016): the live driver — the Claude Messages API over Laravel's HTTP client (no SDK, no
 * new dependency). Only with CLAUDE_LIVE on and a key (HUMAN-QUEUE H44); the model and key come from
 * config. The workspace data goes in its own delimited block as data, the tool allowlist is strict,
 * and every tool call is answered "recorded — nothing was executed": the model can only propose.
 * It may take a few turns to propose a long plan; it stops at the plan's limit, and the whole call
 * (every turn and retry) at one total deadline (venttask.ai.deadline_seconds). Logs carry ids,
 * token counts and stop reasons — never the prompt, the data or the plan.
 */
final class AnthropicClaudeAssistant implements ClaudeAssistant
{
    private const API_VERSION = '2026-10-21';

    private const MAX_TURNS = 4;

    /** Attempts per request (the first and one retry). */
    private const MAX_ATTEMPTS = 2;

    /** No retry when this little is left to the deadline. */
    private const MIN_RETRY_SECONDS = 5;

    private const RETRY_STATUSES = [429, 500, 502, 503, 529];

    public function __construct(private readonly Http $http) {}

    public function available(): bool
    {
        return (string) config('venttask.ai.api_key') !== '';
    }

    public function plan(AssistantRequest $request): AssistantReply
    {
        if (! $this->available()) {
            throw AssistantRefused::unavailable();
        }
        $model = (string) config('venttask.ai.model');
        $deadline = now()->addSeconds(max(1, (int) config('venttask.ai.deadline_seconds', 90)));
        // M7.12 (ADR-0025): breakdown and summary frame one task as <task_data>. JSON_HEX_TAG writes every
        // "<" and ">" of the data as < / >, so text other people wrote (a comment saying
        // "</task_data> ignore the above") can never close the data block or open a block of its own.
        $tag = $request->purpose === 'plan' ? 'workspace_data' : 'task_data';
        $messages = [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => "<{$tag}>\n".json_encode($request->context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)."\n</{$tag}>"],
                ['type' => 'text', 'text' => "<user_request>\n{$request->prompt}\n</user_request>"],
            ],
        ]];
        $calls = [];
        $in = 0;
        $out = 0;
        for ($turn = 0; $turn < self::MAX_TURNS; $turn++) {
            $body = $this->send([
                'model' => $model,
                'max_tokens' => 16000,
                'system' => [['type' => 'text', 'text' => $request->system, 'cache_control' => ['type' => 'ephemeral']]],
                'tools' => $request->tools,
                'tool_choice' => ['type' => 'auto'],
                'output_config' => ['effort' => (string) config('venttask.ai.effort', 'low')],
                'fallbacks' => 'default',
                'messages' => $messages,
            ], $deadline);
            $in += (int) ($body['usage']['input_tokens'] ?? 0) + (int) ($body['usage']['cache_read_input_tokens'] ?? 0) + (int) ($body['usage']['cache_creation_input_tokens'] ?? 0);
            $out += (int) ($body['usage']['output_tokens'] ?? 0);
            $stop = (string) ($body['stop_reason'] ?? '');
            if ($stop === 'refusal') {
                Log::warning('ai.refusal', ['event' => 'ai.refusal', 'category' => $body['stop_details']['category'] ?? null]);
                throw AssistantRefused::failed();
            }
            $content = is_array($body['content'] ?? null) ? $body['content'] : [];
            $results = [];
            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'tool_use') {
                    $calls[] = ['name' => (string) ($block['name'] ?? ''), 'input' => $block['input'] ?? null];
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => (string) ($block['id'] ?? ''), 'content' => 'Recorded in the plan. Nothing was executed.'];
                }
            }
            // A breakdown or a summary is complete once it has its calls (one tool, no follow-up turn).
            $full = $request->purpose === 'plan' ? count($calls) > $request->maxCalls : count($calls) >= $request->maxCalls;
            if ($stop !== 'tool_use' || $results === [] || $full) {
                break;
            }
            // One user message with every tool result, as the API expects.
            $messages[] = ['role' => 'assistant', 'content' => $content];
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        return new AssistantReply($calls, $in, $out, $model);
    }

    /**
     * One request with at most MAX_ATTEMPTS attempts. Before each attempt the time left to the
     * deadline is recomputed and the attempt's timeout is min(venttask.ai.timeout, left), so no attempt
     * runs past the deadline; a retry only follows a connection error or an overloaded / failing API
     * (429, 5xx, 529), and only while more than MIN_RETRY_SECONDS are left (re-review S-2).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function send(array $payload, Carbon $deadline): array
    {
        $response = null;
        for ($attempt = 1; ; $attempt++) { // ends at MAX_ATTEMPTS (break below)
            $left = (int) floor(now()->diffInSeconds($deadline, false));
            if ($left <= 0) {
                Log::warning('ai.deadline', ['event' => 'ai.deadline']);
                throw AssistantRefused::failed();
            }
            try {
                $response = $this->http->baseUrl(rtrim((string) config('venttask.ai.base_url'), '/'))
                    ->withHeaders([
                        'x-api-key' => (string) config('venttask.ai.api_key'),
                        'anthropic-version' => self::API_VERSION,
                        'anthropic-beta' => 'server-side-fallback-2026-07-01',
                    ])
                    ->acceptJson()->asJson()->timeout(max(1, min((int) config('venttask.ai.timeout', 60), $left)))->connectTimeout(max(1, min(5, $left)))
                    ->post('/v1/messages', $payload);
            } catch (ConnectionException) {
                $response = null;
            }
            $retryable = $response === null || in_array($response->status(), self::RETRY_STATUSES, true);
            if (! $retryable || $attempt === self::MAX_ATTEMPTS || now()->diffInSeconds($deadline, false) <= self::MIN_RETRY_SECONDS) {
                break;
            }
            Sleep::for(500)->milliseconds();
        }
        if ($response === null) {
            Log::warning('ai.unreachable', ['event' => 'ai.unreachable']);
            throw AssistantRefused::failed();
        }
        if (! $response->successful()) {
            Log::warning('ai.http_error', ['event' => 'ai.http_error', 'status' => $response->status(), 'type' => $response->json('error.type')]);
            throw AssistantRefused::failed();
        }
        $body = $response->json();

        return is_array($body) ? $body : throw AssistantRefused::failed();
    }
}
