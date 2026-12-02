<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Collaboration\Domain\Events\ProjectDocChanged;
use App\Modules\Platform\Domain\Contracts\ProcessedEvents;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.13 (owner decision 2026-12-01, H57 4): someone newly @-mentioned in a project doc hears it as
 * a mention ("Mentioned" group: Inbox, e-mail, push as they chose); the line opens the page. The
 * save already left out who the previous version mentioned, so one save tells each person once and
 * a later save does not tell them again. Never the author, never who cannot see the project (rule 2).
 */
final class NotifyOnDocMention
{
    public const ACTOR = 'system:docs';

    public function __construct(
        private readonly ProcessedEvents $processed,
        private readonly WorkspaceScope $scope,
        private readonly DocFacts $facts,
        private readonly ProjectAccess $access,
        private readonly MembershipRole $members,
        private readonly ProjectNames $names,
        private readonly Notify $notify,
    ) {}

    public function handle(ProjectDocChanged $event): void
    {
        if ($event->kind !== 'saved' || $event->mentions === [] || ($event->docIds[0] ?? null) === null) {
            return;
        }
        $docId = $event->docIds[0];
        $this->processed->once('notifications', $event->eventId, function () use ($event, $docId): void {
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, $event->workspaceId, 'owner'), function () use ($event, $docId): void {
                $doc = $this->facts->of($docId);
                if ($doc === null) {
                    return; // deleted before anyone heard of it
                }
                $data = [
                    'project_id' => $event->projectId, 'doc_id' => $docId, 'doc_title' => $doc['title'],
                    'title' => $this->names->of([$event->projectId], [])['projects'][$event->projectId]['name'] ?? '',
                ];
                $opening = mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $doc['text']) ?? ''), 0, 160, '…');
                $seeing = $this->seeing($event->workspaceId, $event->projectId, $event->mentions);
                // Review: each person sees the words around their own mention (the page's opening if not found).
                $excerpts = $this->facts->mentionExcerpts($docId, $seeing);
                foreach ($seeing as $sub) {
                    $this->notify->people($event->eventId, $event->workspaceId, 'doc_mentioned', null, $event->actorSub, [$sub], [$event->projectId], [...$data, 'excerpt' => $excerpts[$sub] ?? $opening]);
                }
            });
        });
    }

    /**
     * @param  list<string>  $subs
     * @return list<string> those who are members and may see the project today
     */
    private function seeing(string $workspaceId, string $projectId, array $subs): array
    {
        return array_values(array_filter(array_unique($subs), function (string $sub) use ($workspaceId, $projectId): bool {
            $role = $this->members->of($sub, $workspaceId);

            return $role !== null && $this->access->roleFor(WorkspaceContext::scoped($sub, $workspaceId, $role), $projectId) !== null;
        }));
    }
}
