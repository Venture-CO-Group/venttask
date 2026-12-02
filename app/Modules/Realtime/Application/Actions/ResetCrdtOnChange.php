<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Platform\Domain\Events\OutboxRecorded;
use App\Modules\Realtime\Application\Queries\CrdtSubjects;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M7.10 (ADR-0024): a task changed (after the commit) — if its description is no longer what the
 * CRDT epoch was built on (/v1 PATCH, the assistant, an automation), start a new epoch now and send
 * crdt.reset, so open editors restart from the canonical text at once. Writes that send no event
 * (an import) are caught by the next request of any client (CrdtLog::open). Best effort.
 */
final class ResetCrdtOnChange
{
    public function __construct(
        private readonly CrdtLog $log,
        private readonly WorkspaceScope $scope,
    ) {}

    public function handle(OutboxRecorded $recorded): void
    {
        $event = $recorded->event;
        if (! $event instanceof TaskChanged || ! CrdtSubjects::enabled('task_description')) {
            return;
        }
        try {
            $context = WorkspaceContext::scoped($event->actorSub, $event->workspaceId, 'member');
            $this->scope->run($context, fn () => $this->log->reconcile($context, 'task_description', $event->taskId));
        } catch (Throwable $e) {
            Log::warning('crdt_reconcile_failed', ['event' => 'crdt_reconcile_failed', 'workspace_id' => $event->workspaceId, 'exception' => $e::class]);
        }
    }
}
