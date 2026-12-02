<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Collaboration\Application\Queries\PostFacts;
use App\Modules\Files\Application\Queries\TaskFiles;
use App\Modules\Files\Domain\Events\FileChanged;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * spec 9: an infected upload is quarantined — the uploader and the workspace's admins hear of it.
 * H65 (3), owner decision 2026-12-01: a project post's file the same way, as a line about the post
 * (`post_file_infected`, opens the post) — only to those who may see the project (rule 2).
 */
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
        private readonly PostFacts $posts,
        private readonly DocFacts $docs,
        private readonly ProjectAccess $access,
        private readonly ProjectNames $names,
        private readonly MembershipRole $roles,
    ) {}

    public function handle(FileChanged $event): void
    {
        if ($event->kind !== 'scanned_infected') {
            return;
        }
        if ($event->taskId === '') {
            if ($event->postId !== '') {
                $this->onPost($event);
            } elseif ($event->docId !== '') {
                $this->onDoc($event);
            }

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

    /** H65 (3): a post's file — the line carries the project and the post, and opens the post. */
    private function onPost(FileChanged $event): void
    {
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $context = WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner');
            $this->scope->run($context, function () use ($event, $context): void {
                $file = $this->files->facts($event->fileId);
                // Review S2: a post deleted before the verdict still tells them — the line opens the
                // project's messages (the post itself again if its Undo brings it back).
                $projectId = $this->posts->projectOf($event->postId);
                if ($file === null || $projectId === null) {
                    return;
                }
                $admins = array_column(array_filter($this->members->handle($context), fn (array $m): bool => in_array($m['role'], ['owner', 'admin'], true)), 'sub');
                // Rule 2: only who may see the project today — never a private project's name to anyone else.
                $people = array_values(array_filter(array_unique([$file['uploaded_by'], ...$admins]), function (string $sub) use ($event, $projectId): bool {
                    $role = $this->roles->of($sub, $event->workspaceId);

                    return $role !== null && $this->access->roleFor(WorkspaceContext::scoped($sub, $event->workspaceId, $role), $projectId) !== null;
                }));
                $data = [
                    'project_id' => $projectId, 'post_id' => $event->postId, 'file' => $file['name'],
                    'title' => $this->names->of([$projectId], [])['projects'][$projectId]['name'] ?? '',
                ];
                // One line per file, however often its verdict is told (a stable key, not the event's).
                $this->notify->people("file-infected:{$event->fileId}", $event->workspaceId, 'post_file_infected', null, self::ACTOR, $people, [$projectId], $data);
            });
        });
    }

    /**
     * M7.2 (spec 9: the uploader and the admins hear of an infected file): a project doc's image or
     * attachment — the line names the page and its project and opens the page. Only who may see the
     * project today (rule 2); a page deleted before the verdict still tells them (the project's docs open).
     */
    private function onDoc(FileChanged $event): void
    {
        $this->processed->once('notifications', $event->eventId, function () use ($event): void {
            $context = WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner');
            $this->scope->run($context, function () use ($event, $context): void {
                $file = $this->files->facts($event->fileId);
                $projectId = $this->docs->projectOf($event->docId);
                if ($file === null || $projectId === null) {
                    return;
                }
                $admins = array_column(array_filter($this->members->handle($context), fn (array $m): bool => in_array($m['role'], ['owner', 'admin'], true)), 'sub');
                $people = array_values(array_filter(array_unique([$file['uploaded_by'], ...$admins]), function (string $sub) use ($event, $projectId): bool {
                    $role = $this->roles->of($sub, $event->workspaceId);

                    return $role !== null && $this->access->roleFor(WorkspaceContext::scoped($sub, $event->workspaceId, $role), $projectId) !== null;
                }));
                $data = [
                    'project_id' => $projectId, 'doc_id' => $event->docId, 'doc_title' => $this->docs->titleOf($event->docId) ?? '', 'file' => $file['name'],
                    'title' => $this->names->of([$projectId], [])['projects'][$projectId]['name'] ?? '',
                ];
                $this->notify->people("file-infected:{$event->fileId}", $event->workspaceId, 'doc_file_infected', null, self::ACTOR, $people, [$projectId], $data);
            });
        });
    }
}
