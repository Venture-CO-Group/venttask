<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Projects\Application\Queries\StatusHistory;
use App\Modules\Projects\Domain\Events\ProjectStatusPosted;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.3 N6 (dev note 1): a status update reaches the project's followers — the Inbox, and e-mail as
 * each one's settings say ("Project status" group). Not the author, not who muted the project or
 * can no longer see it; away people get it as their out-of-office routing says (Inbox only).
 */
final class NotifyOnStatusUpdate
{
    public const ACTOR = 'system:status';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly StatusHistory $history,
        private readonly Notify $notify,
        private readonly ProjectNames $names,
    ) {}

    public function handle(ProjectStatusPosted $event): void
    {
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event): void {
                $update = $this->history->one($event->updateId);
                if ($update === null) {
                    return; // deleted before anyone heard of it
                }
                $followers = $this->history->followers(app(WorkspaceContext::class), $event->projectId);
                $text = is_array($update['body']) ? RichText::clean($update['body'], null, true)->text : '';
                $this->notify->people($event->eventId, $event->workspaceId, 'status_update', null, $event->actorSub, $followers, [$event->projectId], [
                    'project_id' => $event->projectId, 'update_id' => $event->updateId, 'status' => $update['status'],
                    'title' => $this->names->of([$event->projectId], [])['projects'][$event->projectId]['name'] ?? '',
                    'excerpt' => mb_substr(trim(preg_replace('/\s+/u', ' ', $text) ?? ''), 0, 140),
                ]);
            });
        });
    }
}
