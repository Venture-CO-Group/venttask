<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Projects\Application\Queries\StatusHistory;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.3 N6 (dev note 2): once a week, the admins of a project without a status update for 7 days are
 * asked to post one — unless the project switched it off, is complete or archived, or the admin is
 * away (out of office). Once per project, person and ISO week: a rerun tells nobody twice.
 */
final class SendStatusReminders
{
    public const ACTOR = 'system:status';

    public function __construct(
        private readonly WorkspaceScope $scope,
        private readonly StatusHistory $history,
        private readonly Notify $notify,
        private readonly OutOfOffice $away,
    ) {}

    /** @param  ConnectionInterface  $db  the owner connection (every workspace), or a scoped one */
    public function run(ConnectionInterface $db, DateTimeImmutable $now): int
    {
        $week = $now->format('o-\WW');
        $sent = 0;
        foreach ($db->table('workspaces')->whereNull('deleted_at')->orderBy('id')->pluck('id') as $workspaceId) { // M6.12: not a deleted one
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, (string) $workspaceId, 'owner'), function () use ($workspaceId, $now, $week, &$sent): void {
                foreach ($this->history->reminderDue($now) as $project) {
                    $admins = array_values(array_filter($project['admins'], fn (string $sub): bool => $this->away->routing($sub, $now) === null));
                    $sent += count($this->notify->people("status-reminder:{$project['project_id']}:{$week}", (string) $workspaceId, 'status_reminder', null, self::ACTOR,
                        $admins, [$project['project_id']], ['project_id' => $project['project_id'], 'title' => $project['name']]));
                }
            });
        }

        return $sent;
    }
}
