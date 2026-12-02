<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Collaboration\Domain\Contracts\AssistantComments;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Domain\Assistant\AssistantRefused;
use App\Modules\Tasks\Domain\Assistant\InvalidToolCall;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;

/**
 * M7.12 (ADR-0025, Figma 167:26642 "Inserted as comment"): the ONLY way an AI summary is written —
 * when the person who asked for it clicks "Insert as comment". It takes back exactly the summary that
 * was shown (its hash, from this person's own recent summary request, once), and posts it through the
 * existing comment Action in their own name (commenters and up; the task still visible: 404 otherwise),
 * marked "AI-assisted": plain text lines in a bullet list, the "Next steps" / "Open questions" headings
 * in their language — no mention, no link, no task link. The log line has ids only.
 */
final class InsertAssistantSummary
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AssistantComments $comments,
        private readonly WorkspaceIntegrations $integrations,
        private readonly Messages $messages,
    ) {}

    /** @return string the new comment's id */
    public function handle(WorkspaceContext $context, string $requestId, string $taskId, mixed $summary, string $language): string
    {
        PlanWithAssistant::guard($context, $this->integrations);
        try {
            $summary = SummarizeWithAssistant::canonical($summary);
        } catch (InvalidToolCall) {
            throw AssistantRefused::planMismatch();
        }

        return $this->db->transaction(function () use ($context, $requestId, $taskId, $summary, $language): string {
            $request = $this->db->table('ai_requests')->where('id', $requestId)->where('sub', $context->sub)->lockForUpdate()->first();
            if ($request === null) {
                throw new ResourceNotFound; // someone else's request, or another workspace's (RLS): not there
            }
            if ($request->purpose !== 'summary' || $request->status !== 'summarized'
                || $request->plan_hash !== SummarizeWithAssistant::hash($taskId, $summary)
                || now()->subMinutes((int) config('venttask.ai.plan_ttl_minutes', 30))->greaterThan($request->created_at)) {
                throw AssistantRefused::planMismatch();
            }
            $id = $this->comments->insert($context, $taskId, [
                ['lines' => $summary['bullets']],
                ['heading' => $this->messages->text($language, 'assistant.taskai.comment.nextSteps'), 'lines' => $summary['next_steps']],
                ['heading' => $this->messages->text($language, 'assistant.taskai.comment.openQuestions'), 'lines' => $summary['open_questions']],
            ]);
            $this->db->table('ai_requests')->where('id', $requestId)->update(['status' => 'inserted', 'applied_at' => now(), 'updated_at' => now()]);
            Log::info('ai.inserted', ['event' => 'ai.inserted', 'workspace_id' => $context->workspaceId, 'ai_request_id' => $requestId, 'comment_id' => $id]);

            return $id;
        });
    }
}
