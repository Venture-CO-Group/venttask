<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\FileRefused;
use App\Modules\Import\Application\Jobs\FetchAsanaProject;
use App\Modules\Import\Domain\Contracts\AsanaApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 11.1 B, ADR-0010: the Asana token import. The token is checked with Asana, sealed for
 * this run only, opened by the jobs that need it, and set to null when the run ends — success
 * or failure — or when the draft is discarded. It is never logged, shown or sent back.
 */
final class AsanaConnection
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly AsanaApi $asana,
        private readonly TokenSealer $sealer,
        private readonly FileStorage $storage,
        private readonly ImportDrafts $drafts,
        private readonly AuditLog $audit,
        private readonly MembershipRole $roles,
    ) {}

    public function available(): bool
    {
        return $this->sealer->available();
    }

    /** @return array{name: string, workspaces: list<array{gid: string, name: string}>} */
    public function connect(WorkspaceContext $context, string $runId, #[\SensitiveParameter] string $token): array
    {
        if (config('venttask.drivers.file_storage') === 'off') {
            throw FileRefused::unavailable(); // the fetched project has nowhere to be kept (H3)
        }
        $this->draft($context, $runId);
        if (! $this->sealer->available()) {
            throw ImportRefused::apiUnavailable();
        }
        $secret = new SecretToken(trim($token));
        $me = $this->asana->me($secret); // a token Asana refuses never gets stored
        $this->db->table('import_runs')->where('id', $runId)->update(['source' => 'api', 'token_sealed' => $this->sealer->seal($secret, $this->aad($context, $runId)), 'updated_at' => now()]);
        $this->audit->record('import.token_connected', $context->workspaceId, 'import_run', $runId, null, null, $context->sub);

        return ['name' => $me['name'], 'workspaces' => $me['workspaces']];
    }

    /** @return list<array{gid: string, name: string, archived: bool, team: string|null}> */
    public function projects(WorkspaceContext $context, string $runId, string $workspaceGid): array
    {
        $this->draft($context, $runId);

        return $this->asana->projects($this->token($context, $runId), $workspaceGid);
    }

    /**
     * The chosen projects become this run's sources; each is read in the background.
     *
     * @param  list<array{gid: string, name: string}>  $projects
     */
    public function choose(WorkspaceContext $context, string $runId, string $workspaceGid, array $projects): void
    {
        $this->draft($context, $runId);
        $this->token($context, $runId); // still there
        $this->db->table('import_runs')->where('id', $runId)->update(['asana_workspace' => $workspaceGid, 'updated_at' => now()]);
        $position = (int) $this->db->table('import_sources')->where('run_id', $runId)->max('position');
        foreach (array_slice($projects, 0, ImportDrafts::MAX_FILES) as $project) {
            if ($this->db->table('import_sources')->where('run_id', $runId)->where('external_id', $project['gid'])->exists()) {
                continue;
            }
            $id = (string) Str::ulid();
            $this->db->table('import_sources')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'run_id' => $runId, 'position' => ++$position, 'status' => 'uploading',
                'file_name' => mb_substr($project['name'], 0, 255), 'file_key' => "{$context->workspaceId}/imports/{$runId}/{$id}", 'file_bytes' => 0,
                'external_id' => $project['gid'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            FetchAsanaProject::dispatch((string) $context->workspaceId, $runId, $id)->afterCommit();
        }
    }

    /** The background read of one project into a snapshot (spec 11.1 B). */
    public function fetch(string $workspaceId, string $runId, string $sourceId): void
    {
        $system = WorkspaceContext::scoped('system:import', $workspaceId, 'owner');
        [$run, $source] = $this->scope->run($system, fn (): array => [
            $this->db->table('import_runs')->where('id', $runId)->first(),
            $this->db->table('import_sources')->where('id', $sourceId)->first(),
        ]);
        if ($run === null || $source === null || $run->status !== 'draft' || ! is_string($run->token_sealed)) {
            return;
        }
        // Who started it must still be allowed to import (spec 5.3) — as they are now.
        $role = $this->scope->run($system, fn (): ?string => $this->roles->of((string) $run->created_by, $workspaceId));
        if (! in_array($role, ['owner', 'admin'], true)) {
            $this->scope->run($system, fn () => $this->forget($runId));

            return;
        }
        $context = WorkspaceContext::scoped((string) $run->created_by, $workspaceId, $role);
        $token = $this->sealer->open((string) $run->token_sealed, $this->aad($context, $runId));
        $project = $this->asana->project($token, (string) $source->external_id);
        $tasks = $this->asana->tasks($token, (string) $source->external_id);
        $snapshot = ['data' => array_map(fn (array $task): array => $this->full($token, $task, 0), $tasks), 'project' => $project];
        $bytes = (string) json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->storage->put((string) $source->file_key, $bytes, 'application/json');
        $this->scope->run($context, function () use ($context, $runId, $sourceId, $bytes, $project): void {
            $this->db->table('import_sources')->where('id', $sourceId)->update(['file_bytes' => strlen($bytes), 'file_name' => mb_substr($project['name'] !== '' ? $project['name'] : 'Asana', 0, 255), 'updated_at' => now()]);
            $this->drafts->recognise($context, $runId, $sourceId);
        });
    }

    /** The token for a running import's downloads; null once it is gone. */
    public function tokenFor(WorkspaceContext $context, string $runId): ?SecretToken
    {
        $sealed = $this->db->table('import_runs')->where('id', $runId)->value('token_sealed');

        return is_string($sealed) ? $this->sealer->open($sealed, $this->aad($context, $runId)) : null;
    }

    /** The background read gave up: the project row says so instead of waiting forever. */
    public function fetchFailed(string $workspaceId, string $sourceId): void
    {
        $this->scope->run(WorkspaceContext::scoped('system:import', $workspaceId, 'owner'), fn () => $this->db->table('import_sources')
            ->where('id', $sourceId)->where('status', 'uploading')->update(['status' => 'unreadable', 'error_code' => 'import_asana_unreachable', 'updated_at' => now()]));
    }

    /**
     * ADR-0010: a token of a draft left alone does not wait for the user — after a day it is gone
     * (they connect again). Returns how many were forgotten.
     */
    public function forgetStale(ConnectionInterface $owner): int
    {
        return $owner->table('import_runs')->whereNotNull('token_sealed')->where('updated_at', '<', now()->subDay())
            ->whereNotIn('status', ['queued', 'running'])->update(['token_sealed' => null]);
    }

    /** ADR-0010: the token does not outlive the run. */
    public function forget(string $runId): void
    {
        $this->db->table('import_runs')->where('id', $runId)->update(['token_sealed' => null]);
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

    private function token(WorkspaceContext $context, string $runId): SecretToken
    {
        return $this->tokenFor($context, $runId) ?? throw ValidationException::withMessages(['token' => 'errors.import_token_gone']);
    }

    /** The sealed token opens only for this run of this workspace. */
    private function aad(WorkspaceContext $context, string $runId): string
    {
        return self::aadFor((string) $context->workspaceId, $runId);
    }

    /** ADR-0019: the same aad for the KEK rotation's SealedColumns registry. */
    public static function aadFor(string $workspaceId, string $runId): string
    {
        return "venttask:import:{$workspaceId}:{$runId}";
    }

    private function draft(WorkspaceContext $context, string $runId): void
    {
        ImportDrafts::requireImporter($context);
        $status = $this->db->table('import_runs')->where('id', $runId)->value('status') ?? throw new ResourceNotFound;
        if ($status !== 'draft') {
            throw ValidationException::withMessages(['run' => 'errors.import_not_draft']);
        }
    }
}
