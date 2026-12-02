<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Jobs;

use App\Modules\Realtime\Application\Actions\RevokeCrdtAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * M7.11 (ADR-0024): checks, off the request, who lost access to the descriptions edited together in
 * a workspace (all of them, one project's or one task's) and tells them. Only ids travel.
 */
final class RevokeLostCrdtAccess implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * @param  'workspace'|'project'|'task'  $scope
     * @param  list<string>|null  $subs  who may have lost it (null: every member of the workspace)
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $scope,
        public readonly string $scopeId,
        public readonly ?array $subs,
    ) {
        $this->onConnection((string) config('venttask.realtime.queue_connection'));
        $this->onQueue('realtime');
    }

    public function handle(RevokeCrdtAccess $revoke): void
    {
        $revoke->check($this->workspaceId, $this->scope, $this->scopeId, $this->subs);
    }
}
