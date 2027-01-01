<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\FileRefused;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Import\Infrastructure\Readers\TextFile;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Spec 11.1 B, ADR-0010, ADR-0028: an import with the user's own token of another service. The token
 * is checked there, sealed for this run only, opened by the jobs that need it, and set to null when
 * the run ends — success or failure — or when the draft is discarded. It is never logged, shown or
 * sent back, and it belongs to one service: `import_runs.api_provider` says which, and the other
 * service's connection does not get it.
 */
abstract class ApiConnection
{
    public function __construct(
        protected readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly TokenSealer $sealer,
        private readonly FileStorage $storage,
        private readonly ImportDrafts $drafts,
        private readonly AuditLog $audit,
        private readonly MembershipRole $roles,
    ) {}

    abstract protected function provider(): string;

    /** What a source is called when the service gives no name; also the code of "it gave up". */
    abstract protected function unreachable(): ImportRefused;

    abstract protected function queueFetch(string $workspaceId, string $runId, string $sourceId): void;

    /** @return array{name: string, snapshot: array<string, mixed>} */
    abstract protected function snapshot(SecretToken $token, string $externalId): array;

    public function available(): bool
    {
        return $this->sealer->available();
    }

    /**
     * @template T
     *
     * @param  \Closure(SecretToken): T  $check  asks the service who this is: a token it refuses never gets stored
     * @return T
     */
    protected function keep(WorkspaceContext $context, string $runId, #[\SensitiveParameter] string $token, \Closure $check): mixed
    {
        if (config('venttask.drivers.file_storage') === 'off') {
            throw FileRefused::unavailable(); // what is fetched has nowhere to be kept (H3)
        }
        $this->draft($context, $runId);
        if (! $this->available()) {
            throw ImportRefused::apiUnavailable();
        }
        $this->sameService($runId);
        $secret = new SecretToken(trim($token));
        $answer = $check($secret);
        // The service took its time: the run may have started, ended or chosen from another one since.
        $this->lockDraft($runId);
        $this->sameService($runId);
        $this->db->table('import_runs')->where('id', $runId)->update(['source' => 'api', 'token_sub' => $context->sub, 'api_provider' => $this->provider(), 'token_sealed' => $this->sealer->seal($secret, $this->aad($context, $runId)), 'updated_at' => now()]);
        $this->audit->record('import.token_connected', $context->workspaceId, 'import_run', $runId, null, ['provider' => $this->provider()], $context->sub);

        return $answer;
    }

    /**
     * The chosen projects become this run's sources; each is read in the background.
     *
     * @param  list<array{id: string, name: string}>  $chosen
     */
    protected function enqueue(WorkspaceContext $context, string $runId, array $chosen): void
    {
        $this->lockDraft($runId);
        $sources = $this->db->table('import_sources')->where('run_id', $runId)->get(['external_id', 'position']);
        $position = (int) $sources->max('position');
        $new = collect($chosen)->unique('id')->whereNotIn('id', $sources->pluck('external_id')->filter()->all());
        if ($sources->count() + $new->count() > ImportDrafts::MAX_FILES) {
            throw ImportRefused::tooManyFiles();
        }
        foreach ($new as $one) {
            $id = (string) Str::ulid();
            $this->db->table('import_sources')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'run_id' => $runId, 'position' => ++$position, 'status' => 'uploading',
                'file_name' => mb_substr($one['name'], 0, 255), 'file_key' => "{$context->workspaceId}/imports/{$runId}/{$id}", 'file_bytes' => 0,
                'external_id' => $one['id'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->queueFetch((string) $context->workspaceId, $runId, $id);
        }
        $this->audit->record('import.sources_chosen', $context->workspaceId, 'import_run', $runId, null, ['provider' => $this->provider(), 'count' => $new->count()], $context->sub);
    }

    /** The background read of one project into a snapshot (spec 11.1 B). */
    public function fetch(string $workspaceId, string $runId, string $sourceId): void
    {
        $system = WorkspaceContext::scoped('system:import', $workspaceId, 'owner');
        [$run, $source] = $this->scope->run($system, fn (): array => [
            $this->db->table('import_runs')->where('id', $runId)->first(),
            $this->db->table('import_sources')->where('id', $sourceId)->first(),
        ]);
        if ($run === null || $source === null || $run->status !== 'draft') {
            return;
        }
        // Who started it must still be allowed to import (spec 5.3) — as they are now.
        $role = $this->scope->run($system, fn (): ?string => $this->roles->of((string) $run->created_by, $workspaceId));
        if (! in_array($role, ['owner', 'admin'], true)) {
            $this->scope->run($system, fn () => $this->forget($runId));

            return;
        }
        $context = WorkspaceContext::scoped((string) $run->created_by, $workspaceId, $role);
        $token = $this->scope->run($context, fn (): ?SecretToken => $this->tokenFor($context, $runId));
        if ($token === null) {
            $this->fetchFailed($workspaceId, $sourceId);

            return;
        }
        ['name' => $name, 'snapshot' => $snapshot] = $this->snapshot($token, (string) $source->external_id);
        $bytes = (string) json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        unset($snapshot);
        if (strlen($bytes) > TextFile::MAX_BYTES) {
            $this->fetchFailed($workspaceId, $sourceId, ImportRefused::tooLarge());

            return;
        }
        $key = (string) $source->file_key;
        $wanted = fn (bool $lock): bool => $this->db->table('import_runs')->where('id', $runId)->where('status', 'draft')->when($lock, fn ($q) => $q->lockForUpdate())->exists()
            && $this->db->table('import_sources')->where('id', $sourceId)->when($lock, fn ($q) => $q->lockForUpdate())->exists();
        if (! $this->scope->run($context, fn (): bool => $wanted(false))) {
            return; // discarded while it was read
        }
        $this->storage->put($key, $bytes, 'application/json');
        $save = function () use ($context, $runId, $sourceId, $bytes, $name, $source, $key, $wanted): void {
            if (! $wanted(true)) {
                $this->storage->delete($key); // discarded just now: nothing would point at these people's names any more

                return;
            }
            $this->db->table('import_sources')->where('id', $sourceId)->update(['file_bytes' => strlen($bytes), 'file_name' => mb_substr($name !== '' ? $name : (string) $source->file_name, 0, 255), 'updated_at' => now()]);
            $this->drafts->recognise($context, $runId, $sourceId);
        };

        try {
            $this->scope->run($context, $save);
        } catch (QueryException) {
            throw new RuntimeException('The snapshot could not be saved.'); // the original holds its rows, and failed_jobs would keep them
        }
    }

    /** The token for a running import's downloads; null once it is gone, or when it is another service's. */
    public function tokenFor(WorkspaceContext $context, string $runId): ?SecretToken
    {
        $run = $this->db->table('import_runs')->where('id', $runId)->first(['token_sealed', 'api_provider']);

        return $run !== null && is_string($run->token_sealed) && ($run->api_provider ?? 'asana') === $this->provider()
            ? $this->sealer->open($run->token_sealed, $this->aad($context, $runId))
            : null;
    }

    /** The background read gave up: the project row says so instead of waiting forever. */
    public function fetchFailed(string $workspaceId, string $sourceId, ?\Throwable $why = null): void
    {
        $code = ($why instanceof ImportRefused ? $why : $this->unreachable())->errorCode();
        $this->scope->run(WorkspaceContext::scoped('system:import', $workspaceId, 'owner'), fn () => $this->db->table('import_sources')
            ->where('id', $sourceId)->where('status', 'uploading')->update(['status' => 'unreadable', 'error_code' => $code, 'updated_at' => now()]));
    }

    /**
     * ADR-0010: a token of a draft left alone does not wait for the user — after a day it is gone
     * (they connect again). Every service's. Returns how many were forgotten.
     */
    public function forgetStale(ConnectionInterface $owner): int
    {
        $stale = fn () => $owner->table('import_runs')->where('updated_at', '<', now()->subDay());
        $forgotten = $stale()->whereNotNull('token_sealed')->update(['token_sealed' => null]);
        // Queued or running without a sign of life for a day: its job was lost, it will not end by itself.
        $stale()->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'error_code' => 'import_failed', 'progress' => null, 'finished_at' => now(),
            'undo_until' => now()->addDays((int) config('venttask.asana.undo_days', 7)), 'updated_at' => now()]);

        return $forgotten;
    }

    /** ADR-0010: the token does not outlive the run. */
    public function forget(string $runId): void
    {
        $this->db->table('import_runs')->where('id', $runId)->update(['token_sealed' => null]);
    }

    protected function token(WorkspaceContext $context, string $runId): SecretToken
    {
        // Another admin sees the draft, not what my token sees.
        $mine = $this->db->table('import_runs')->where('id', $runId)->where(fn ($q) => $q->whereNull('token_sub')->orWhere('token_sub', $context->sub))->exists();

        return ($mine ? $this->tokenFor($context, $runId) : null) ?? throw ValidationException::withMessages(['token' => 'errors.import_token_gone']);
    }

    private function lockDraft(string $runId): void
    {
        $status = $this->db->table('import_runs')->where('id', $runId)->lockForUpdate()->value('status') ?? throw new ResourceNotFound;
        if ($status !== 'draft') {
            throw ValidationException::withMessages(['run' => 'errors.import_not_draft']);
        }
    }

    /** Sources chosen from the other service still need the token that is there. */
    private function sameService(string $runId): void
    {
        $other = $this->db->table('import_runs')->where('id', $runId)->value('api_provider') ?? 'asana';
        if ($other !== $this->provider() && $this->db->table('import_sources')->where('run_id', $runId)->whereNotNull('external_id')->exists()) {
            throw ImportRefused::oneService();
        }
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

    protected function draft(WorkspaceContext $context, string $runId): void
    {
        ImportDrafts::requireImporter($context);
        $status = $this->db->table('import_runs')->where('id', $runId)->value('status') ?? throw new ResourceNotFound;
        if ($status !== 'draft') {
            throw ValidationException::withMessages(['run' => 'errors.import_not_draft']);
        }
    }
}
