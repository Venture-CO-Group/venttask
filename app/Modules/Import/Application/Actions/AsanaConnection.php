<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Import\Application\Jobs\FetchAsanaProject;
use App\Modules\Import\Domain\Contracts\AsanaApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** Spec 11.1 B, ADR-0010: the Asana token import; what happens to the token is ApiConnection's. */
final class AsanaConnection extends ApiConnection
{
    public function __construct(
        private readonly AsanaApi $asana,
        ConnectionInterface $db,
        WorkspaceScope $scope,
        TokenSealer $sealer,
        FileStorage $storage,
        ImportDrafts $drafts,
        AuditLog $audit,
        MembershipRole $roles,
    ) {
        parent::__construct($db, $scope, $sealer, $storage, $drafts, $audit, $roles);
    }

    /** @return array{name: string, workspaces: list<array{gid: string, name: string}>} */
    public function connect(WorkspaceContext $context, string $runId, #[\SensitiveParameter] string $token): array
    {
        $me = $this->keep($context, $runId, $token, $this->asana->me(...));

        return ['name' => $me['name'], 'workspaces' => $me['workspaces']];
    }

    /** @return list<array{gid: string, name: string, archived: bool, team: string|null}> */
    public function projects(WorkspaceContext $context, string $runId, string $workspaceGid): array
    {
        $this->draft($context, $runId);

        return $this->asana->projects($this->token($context, $runId), $workspaceGid);
    }

    /** @param  list<array{gid: string, name: string}>  $projects */
    public function choose(WorkspaceContext $context, string $runId, string $workspaceGid, array $projects): void
    {
        $this->draft($context, $runId);
        $this->token($context, $runId); // still there
        $this->db->table('import_runs')->where('id', $runId)->update(['asana_workspace' => $workspaceGid, 'updated_at' => now()]);
        $this->enqueue($context, $runId, array_map(fn (array $p): array => ['id' => $p['gid'], 'name' => $p['name']], $projects));
    }

    protected function provider(): string
    {
        return 'asana';
    }

    protected function unreachable(): ImportRefused
    {
        return ImportRefused::asanaUnreachable();
    }

    protected function queueFetch(string $workspaceId, string $runId, string $sourceId): void
    {
        FetchAsanaProject::dispatch($workspaceId, $runId, $sourceId)->afterCommit();
    }

    protected function snapshot(SecretToken $token, string $externalId): array
    {
        $project = $this->asana->project($token, $externalId);
        $tasks = $this->asana->tasks($token, $externalId);

        return ['name' => $project['name'], 'snapshot' => ['data' => array_map(fn (array $task): array => $this->full($token, $task, 0), $tasks), 'project' => $project]];
    }

    /**
     * A task with its subtasks (any depth), comments and attachments.
     *
     * @param  array<string, mixed>  $task
     * @return array<string, mixed>
     */
    private function full(SecretToken $token, array $task, int $depth): array
    {
        $gid = (string) $task['gid'];
        $task['__comments'] = $this->asana->comments($token, $gid);
        $task['__time_entries'] = $this->asana->timeEntries($token, $gid); // M6.4 T5
        $task['__attachments'] = array_map(fn (array $a): array => ['gid' => (string) $a['gid'], 'name' => (string) ($a['name'] ?? ''), 'host' => (string) ($a['host'] ?? 'external'), 'view_url' => $a['view_url'] ?? null],
            $this->asana->attachments($token, $gid));
        $task['subtasks'] = (int) ($task['num_subtasks'] ?? 0) > 0 && $depth < 20
            ? array_map(fn (array $sub): array => $this->full($token, [...$sub, 'parent' => ['gid' => $gid]], $depth + 1), $this->asana->subtasks($token, $gid))
            : [];

        return $task;
    }
}
