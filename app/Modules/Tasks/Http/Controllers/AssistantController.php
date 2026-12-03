<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Controllers;

use App\Modules\Tasks\Application\Actions\ApplyAssistantPlan;
use App\Modules\Tasks\Application\Actions\BreakDownWithAssistant;
use App\Modules\Tasks\Application\Actions\InsertAssistantSummary;
use App\Modules\Tasks\Application\Actions\PlanWithAssistant;
use App\Modules\Tasks\Application\Actions\SummarizeWithAssistant;
use App\Modules\Tasks\Http\Requests\AssistantApplyRequest;
use App\Modules\Tasks\Http\Requests\AssistantInsertSummaryRequest;
use App\Modules\Tasks\Http\Requests\AssistantPlanRequest;
use App\Modules\Tasks\Http\Requests\AssistantTaskRequest;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\JsonResponse;

/**
 * M6.9 (ADR-0016): "Ask ventTask" — a prompt becomes a plan to preview (nothing saved), and Apply
 * runs the lines the person kept. Thin: the rules live in PlanWithAssistant and ApplyAssistantPlan.
 * Neither answer is kept for an Idempotency-Key replay (a plan holds content, Apply an Undo token).
 */
final class AssistantController
{
    public function plan(AssistantPlanRequest $request, string $slug, WorkspaceContext $context, PlanWithAssistant $plan): JsonResponse
    {
        $locale = (string) ($request->validated('locale') ?? app()->getLocale());
        $result = $plan->handle($context, (string) $request->validated('prompt'), $locale);
        if (isset($result['refused'])) {
            // Answered as an error, but the request's row stays (it counts against the quota).
            $e = $result['refused'];

            return new JsonResponse(['message' => $e->getMessage(), 'errors' => (object) [], 'code' => $e->errorCode()], $e->getStatusCode(), $e->getHeaders());
        }

        return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store, private']);
    }

    /** M7.12: "Break down into subtasks" — a plan of subtasks of this task (Apply: the endpoint below). */
    public function breakdown(AssistantTaskRequest $request, string $slug, string $task, WorkspaceContext $context, BreakDownWithAssistant $breakdown): JsonResponse
    {
        return $this->answer($breakdown->handle($context, $task, (string) ($request->validated('locale') ?? app()->getLocale())));
    }

    /** M7.12: "Summarize" — a summary to read; nothing is written. */
    public function summary(AssistantTaskRequest $request, string $slug, string $task, WorkspaceContext $context, SummarizeWithAssistant $summary): JsonResponse
    {
        return $this->answer($summary->handle($context, $task, (string) ($request->validated('locale') ?? app()->getLocale())));
    }

    /** M7.12: "Insert as comment" — the summary that was shown, as the person's own comment. */
    public function insertSummary(AssistantInsertSummaryRequest $request, string $slug, string $aiRequest, WorkspaceContext $context, InsertAssistantSummary $insert): JsonResponse
    {
        $id = $insert->handle($context, $aiRequest, (string) $request->validated('task_id'), $request->validated('summary'), (string) ($request->validated('locale') ?? app()->getLocale()));

        return new JsonResponse(['data' => ['comment_id' => $id]], 201, ['Cache-Control' => 'no-store, private']);
    }

    /** @param  array<string, mixed>  $result */
    private function answer(array $result): JsonResponse
    {
        if (isset($result['refused'])) {
            // Answered as an error, but the request's row stays (it counts against the quota).
            $e = $result['refused'];

            return new JsonResponse(['message' => $e->getMessage(), 'errors' => (object) [], 'code' => $e->errorCode()], $e->getStatusCode(), $e->getHeaders());
        }

        return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function apply(AssistantApplyRequest $request, string $slug, string $aiRequest, WorkspaceContext $context, ApplyAssistantPlan $apply): JsonResponse
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = array_values((array) $request->validated('lines'));
        /** @var list<int> $selected */
        $selected = array_values(array_map('intval', (array) $request->validated('selected')));
        $picks = [];
        foreach ((array) ($request->validated('picks') ?? []) as $line => $sub) {
            $picks[(int) $line] = (string) $sub;
        }
        $result = $apply->handle($context, $aiRequest, $lines, $selected, $picks, (string) ($request->validated('locale') ?? app()->getLocale()));

        return new JsonResponse([
            'data' => ['count' => $result['count'], 'project_id' => $result['project_id']],
            'undo_token' => $result['undo']->token,
            'undo_expires_at' => $result['undo']->expiresAt->format(DATE_ATOM),
        ], 200, ['Cache-Control' => 'no-store, private']);
    }
}
