<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Import\Domain\Events\ImportProgressed;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * spec 11.2 step 5: the import goes on with the wizard closed — when it ends, its starter finds it
 * in the Inbox. The letter is the import's own report (its option), so this line is Inbox-only.
 */
final class NotifyOnImport
{
    public const ACTOR = 'system:import';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly Notify $notify,
    ) {}

    public function handle(ImportProgressed $event): void
    {
        $kind = match ($event->kind) {
            'done', 'cancelled' => 'import_finished',
            'failed' => 'import_failed',
            default => null,
        };
        if ($kind === null) {
            return;
        }
        $this->processed->once('notifications', $event->eventId, function () use ($event, $kind): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event, $kind): void {
                $this->notify->people($event->eventId, $event->workspaceId, $kind, null, self::ACTOR, [$event->sub], [], ['run_id' => $event->runId], email: false);
            });
        });
    }
}
