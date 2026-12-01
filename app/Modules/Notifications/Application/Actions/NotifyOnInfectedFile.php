<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Files\Application\Queries\TaskFiles;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** spec 9: an infected upload is quarantined — the uploader and the workspace's admins hear of it. */
final class NotifyOnInfectedFile
{
    public const ACTOR = 'system:files';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly TaskFiles $files,
        private readonly TaskFacts $tasks,
        private readonly WorkspaceMembers $members,
        private readonly Notify $notify,
    ) {}

    public function handle(FileChanged $event): void
    {
        // M6.10: a post's file has no task to point at — its chip shows "infected" to everyone instead.
        if ($event->kind !== 'scanned_infected' || $event->taskId === '') {
            return;
        }
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $context = WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner');
            $this->scope->run($context, function () use ($event, $context): void {
                $file = $this->files->facts($event->fileId);
                $task = $this->tasks->of($event->taskId);
                if ($file === null || $task === null) {
                    return;
                }
                $admins = array_column(array_filter($this->members->handle($context), fn (array $m): bool => in_array($m['role'], ['owner', 'admin'], true)), 'sub');
                $this->notify->people($event->eventId, $event->workspaceId, 'file_infected', $event->taskId, self::ACTOR, [$file['uploaded_by'], ...$admins], $task['project_ids'], ['title' => $task['title'], 'file' => $file['name']]);
            });
        });
    }
}
