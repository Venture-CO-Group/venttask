<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Jobs;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceAware;
use App\Modules\Tenancy\Domain\Queue\WithWorkspaceContext;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M7.13 (ADR-0026, security review I1): the source's `task.copied_out` row when writing it right
 * after the copy failed — retried until it is there, in the source's scope (WithWorkspaceContext).
 * It is the source admin's only trace that data left, so it is not given up quietly: every failed
 * attempt is logged (ids only), the last one as an error to alert on.
 */
final class RecordCopiedOut implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 10;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 300, 900];

    /** @param  array<string, mixed>  $after */
    public function __construct(
        public readonly string $sub,
        public readonly string $workspaceId,
        public readonly string $role,
        public readonly string $taskId,
        public readonly array $after,
    ) {}

    public function workspaceContext(): WorkspaceContext
    {
        return WorkspaceContext::scoped($this->sub, $this->workspaceId, $this->role);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new WithWorkspaceContext];
    }

    public function handle(AuditLog $audit): void
    {
        $audit->record('task.copied_out', $this->workspaceId, 'task', $this->taskId, null, $this->after, $this->sub);
    }

    public function failed(Throwable $e): void
    {
        Log::error('copy_to_workspace.audit_lost', ['workspace_id' => $this->workspaceId, 'task_id' => $this->taskId, 'event' => 'task.copied_out', 'error' => $e::class]);
    }
}
