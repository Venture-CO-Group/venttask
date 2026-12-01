<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Export\Domain\Events\ExportFinished;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** spec 11.6: the workspace archive is ready (or failed) — the requester hears it in the Inbox and by e-mail. */
final class NotifyOnExport
{
    public const ACTOR = 'system:export';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly Notify $notify,
    ) {}

    public function handle(ExportFinished $event): void
    {
        $kind = ($event->projectId !== null ? 'project_' : '').($event->kind === 'ready' ? 'export_ready' : 'export_failed');
        $this->processed->once('notifications', $event->eventId, function () use ($event, $kind): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event, $kind): void {
                $this->notify->people($event->eventId, $event->workspaceId, $kind, null, self::ACTOR, [$event->sub], [], ['export_id' => $event->exportId, ...($event->projectId !== null ? ['project_id' => $event->projectId, 'expires_at' => $event->expiresAt] : [])]);
            });
        });
    }
}
