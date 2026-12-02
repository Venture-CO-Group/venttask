<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Queries;

use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Search\Application\Actions\RecordRecentItem;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskFacts;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;

/**
 * M6.1 U2 (spec 23.1, Figma 137:18054): what I opened last in this workspace, newest first. Every
 * item is checked against what I may see now: a deleted, trashed or no-longer-visible one is
 * dropped, never shown greyed out (404 rule); a task's project is named only if I see that project.
 *
 * M7.2 (a): project docs too — a live page of a project I see now (a page in the doc trash, or of a
 * project that turned private for me, drops out), with its project's name ("Doc · project · when").
 */
final class RecentItems
{
    public const MAX = 10;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly ProjectAccess $projects,
        private readonly TaskFacts $facts,
        private readonly DocFacts $docs,
    ) {}

    /** @return list<array<string, mixed>> */
    public function handle(WorkspaceContext $context, int $limit = self::MAX): array
    {
        $rows = $this->db->table('recent_items')->where('sub', $context->sub)
            ->orderByDesc('opened_at')->orderByDesc('id')->limit(RecordRecentItem::KEEP)
            ->get(['item_type', 'item_id', 'opened_at'])->all();
        $ids = fn (string $type): array => array_values(array_map(fn (object $r): string => trim((string) $r->item_id), array_filter($rows, fn (object $r): bool => $r->item_type === $type)));

        $tasks = array_flip($this->tasks->visibleIds($context, $ids('task')));
        $titles = $this->facts->titles(array_keys($tasks));
        $taskProjects = [];
        foreach (array_keys($tasks) as $taskId) {
            $taskProjects[$taskId] = $this->facts->of($taskId)['project_ids'] ?? [];
        }
        $docs = $this->docs->live($ids('doc'));
        $visibleProjects = array_flip($this->projects->visibleIds($context, array_values(array_unique([...$ids('project'), ...array_merge([], ...array_values($taskProjects)), ...array_column($docs, 'project_id')]))));
        $projects = $this->projectRows(array_keys($visibleProjects));

        $items = [];
        foreach ($rows as $row) {
            $id = trim((string) $row->item_id);
            $openedAt = Carbon::parse((string) $row->opened_at)->utc()->toIso8601ZuluString();
            if ($row->item_type === 'task' && isset($tasks[$id], $titles[$id])) {
                $project = null;
                foreach ($taskProjects[$id] as $projectId) {
                    if (isset($projects[$projectId])) {
                        $project = ['id' => $projectId, 'name' => $projects[$projectId]['name']];
                        break;
                    }
                }
                $items[] = ['type' => 'task', 'id' => $id, 'title' => $titles[$id]['title'], 'completed' => $titles[$id]['completed'], 'project' => $project, 'opened_at' => $openedAt];
            } elseif ($row->item_type === 'project' && isset($projects[$id])) {
                $items[] = ['type' => 'project', 'id' => $id, 'title' => $projects[$id]['name'], 'icon' => $projects[$id]['icon'], 'color' => $projects[$id]['color'], 'opened_at' => $openedAt];
            } elseif ($row->item_type === 'doc' && isset($docs[$id], $projects[$docs[$id]['project_id']])) {
                $projectId = $docs[$id]['project_id'];
                $items[] = ['type' => 'doc', 'id' => $id, 'title' => $docs[$id]['title'], 'project' => ['id' => $projectId, 'name' => $projects[$projectId]['name']], 'opened_at' => $openedAt];
            }
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * @param  list<string>  $ids  visible ones only
     * @return array<string, array{name: string, icon: string|null, color: string|null}>
     */
    private function projectRows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->db->table('projects')->whereIn('id', $ids)->get(['id', 'name', 'icon', 'color'])
            ->mapWithKeys(fn (object $p): array => [trim((string) $p->id) => ['name' => (string) $p->name, 'icon' => $p->icon, 'color' => $p->color]])->all();
    }
}
