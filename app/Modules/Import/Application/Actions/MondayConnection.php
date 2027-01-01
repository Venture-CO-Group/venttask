<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Import\Application\Jobs\FetchMondayBoard;
use App\Modules\Import\Domain\Contracts\MondayApi;
use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** ADR-0028: the monday.com token import; what happens to the token is ApiConnection's. */
final class MondayConnection extends ApiConnection
{
    public function __construct(
        private readonly MondayApi $monday,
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

    public function available(): bool
    {
        return $this->monday->available() && parent::available();
    }

    /** @return array{name: string, account: string} */
    public function connect(WorkspaceContext $context, string $runId, #[\SensitiveParameter] string $token): array
    {
        return $this->keep($context, $runId, $token, $this->monday->me(...));
    }

    /** @return list<array{id: string, name: string, workspace: string|null}> */
    public function boards(WorkspaceContext $context, string $runId): array
    {
        $this->draft($context, $runId);

        return $this->monday->boards($this->token($context, $runId));
    }

    /** @param  list<array{id: string, name: string}>  $boards */
    public function choose(WorkspaceContext $context, string $runId, array $boards): void
    {
        $this->draft($context, $runId);
        $this->token($context, $runId); // still there
        $this->db->table('import_runs')->where('id', $runId)->update(['updated_at' => now()]);
        $this->enqueue($context, $runId, $boards);
    }

    protected function provider(): string
    {
        return 'monday';
    }

    protected function unreachable(): ImportRefused
    {
        return ImportRefused::mondayUnreachable();
    }

    protected function queueFetch(string $workspaceId, string $runId, string $sourceId): void
    {
        FetchMondayBoard::dispatch($workspaceId, $runId, $sourceId)->afterCommit();
    }

    /** Few calls, many at once: a monday account has a daily number of them (200 on the free plan). */
    protected function snapshot(SecretToken $token, string $externalId): array
    {
        $board = $this->monday->board($token, $externalId);
        $ids = [];
        $people = [];
        foreach ($board['items'] as $item) {
            foreach ([$item, ...(array) ($item['subitems'] ?? [])] as $one) {
                $ids[] = (string) $one['id'];
                foreach ((array) ($one['column_values'] ?? []) as $value) {
                    foreach ((array) ($value['persons_and_teams'] ?? []) as $entity) {
                        if (($entity['kind'] ?? null) === 'person') {
                            $people[(string) $entity['id']] = true;
                        }
                    }
                }
            }
        }

        return ['name' => $board['name'], 'snapshot' => ['monday' => [
            ...$board,
            'updates' => $this->monday->updates($token, $ids),
            'users' => $people === [] ? [] : $this->monday->users($token, array_map(strval(...), array_keys($people))),
        ]]];
    }
}
