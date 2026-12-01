<?php

declare(strict_types=1);

namespace App\Modules\Export\Http\Controllers;

use App\Modules\Export\Application\Actions\WorkspaceExports;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;

/**
 * M6.12 (spec 18: "30-day export window after a workspace is deleted"): the owner takes the whole
 * deleted workspace out — the same archive and the same background build as Settings · Import &
 * export, reached from their account instead of the (now 404) workspace. Only the owner, only within
 * the window; anything else is 404 (the context comes from the owner's membership, on the server).
 */
final class DeletedWorkspaceExportController
{
    public function __construct(
        private readonly DeletedWorkspaces $deleted,
        private readonly WorkspaceScope $scope,
    ) {}

    public function index(WorkspaceContext $me, ConnectionInterface $db, string $workspace): JsonResponse
    {
        return $this->as($me, $workspace, function (WorkspaceContext $context) use ($db): JsonResponse {
            $rows = $db->table('export_runs')->where('created_by', $context->sub)->whereNull('project_id')->orderByDesc('created_at')->limit(20)->get()->map(fn (object $r): array => [
                'id' => (string) $r->id, 'status' => (string) $r->status, 'bytes' => $r->bytes === null ? null : (int) $r->bytes,
                'created_at' => (string) $r->created_at, 'expires_at' => $r->expires_at,
            ])->all();

            return new JsonResponse(['data' => $rows], 200, ['Cache-Control' => 'no-store, private']);
        });
    }

    public function request(WorkspaceContext $me, WorkspaceExports $exports, string $workspace): JsonResponse
    {
        return $this->as($me, $workspace, fn (WorkspaceContext $context): JsonResponse => new JsonResponse(['data' => ['id' => $exports->request($context)]], 202));
    }

    public function download(WorkspaceContext $me, WorkspaceExports $exports, string $workspace, string $export): JsonResponse
    {
        return $this->as($me, $workspace, fn (WorkspaceContext $context): JsonResponse => new JsonResponse(['data' => ['url' => $exports->download($context, $export)]], 200, ['Cache-Control' => 'no-store, private']));
    }

    /** @param  Closure(WorkspaceContext): JsonResponse  $callback */
    private function as(WorkspaceContext $me, string $workspace, Closure $callback): JsonResponse
    {
        $found = $this->deleted->forOwner($me->sub, $workspace) ?? throw new ResourceNotFound;

        return $this->scope->run($found['context'], fn (): JsonResponse => $callback($found['context']));
    }
}
