<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * What the search index knows about tasks (spec 7.6, M2.5) — call inside the workspace's scope.
 * Besides the words (title, description, comments) each document carries who may find it, so the
 * search token can filter before anything leaves Meilisearch (ADR-0003 visibility):
 *  - in_project: the root is in a live project; open: one of them is visible to every member;
 *  - readers: the members of its projects, or — a private task — its creator and assignee.
 * A task that nobody can find any more (deleted, or only in trashed projects) comes back in `gone`.
 */
final class TaskSearchDocuments
{
    private const COMMENTS_CHARS = 20000;

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @param  list<string>  $ids
     * @return array{documents: list<array<string, mixed>>, gone: list<string>}
     */
    public function forIds(array $ids): array
    {
        if ($ids === []) {
            return ['documents' => [], 'gone' => []];
        }
        $rows = $this->db->select(
            "select t.id, t.workspace_id, t.title, t.description_text, t.due_on, t.completed_at, t.deleted_at,
                    r.created_by, r.assignee_sub, r.deleted_at as root_deleted_at,
                    coalesce((select json_agg(ra.sub) from task_assignees ra where ra.task_id = t.root_id), '[]') as root_assignees,
                    exists (select 1 from project_tasks x where x.task_id = t.root_id) as in_any_project,
                    coalesce((select json_agg(json_build_object('id', p.id, 'name', p.name, 'color', p.color, 'visibility', p.visibility, 'archived', p.archived_at is not null) order by p.name)
                              from project_tasks pt join projects p on p.id = pt.project_id and p.deleted_at is null where pt.task_id = t.root_id), '[]') as projects,
                    coalesce((select json_agg(distinct pm.sub) from project_tasks pt join projects mp on mp.id = pt.project_id and mp.deleted_at is null join project_members pm on pm.project_id = pt.project_id where pt.task_id = t.root_id), '[]') as members,
                    (select left(string_agg(c.body_text, ' ' order by c.created_at), ?) from comments c where c.task_id = t.id and c.deleted_at is null) as comments
             from tasks t join tasks r on r.id = t.root_id
             where t.id = any(?::char(26)[])",
            [self::COMMENTS_CHARS, '{'.implode(',', $ids).'}'],
        );
        $documents = [];
        $found = [];
        foreach ($rows as $row) {
            /** @var list<array{id: string, name: string, color: string|null, visibility: string, archived: bool}> $projects */
            $projects = json_decode((string) $row->projects, true) ?: [];
            if ($row->deleted_at !== null || $row->root_deleted_at !== null || ($row->in_any_project && $projects === [])) {
                continue; // in the trash, or only in trashed projects: nobody finds it
            }
            $found[] = trim((string) $row->id);
            $inProject = $projects !== [];
            $readers = json_decode((string) $row->members, true) ?: [];
            if (! $inProject) {
                // A private task: its creator and every assignee of its root (ADR-0027).
                $readers = array_values(array_filter([(string) $row->created_by, (string) ($row->assignee_sub ?? ''), ...array_map('strval', json_decode((string) $row->root_assignees, true) ?: [])]));
            }
            $documents[] = [
                'id' => trim((string) $row->id),
                'workspace_id' => trim((string) $row->workspace_id),
                'title' => (string) $row->title,
                'text' => (string) ($row->description_text ?? ''),
                'comments' => (string) ($row->comments ?? ''),
                'projects' => array_map(fn (array $p): array => ['id' => trim((string) $p['id']), 'name' => (string) $p['name'], 'color' => $p['color']], $projects),
                'due_on' => $row->due_on,
                'completed' => $row->completed_at !== null,
                'in_project' => $inProject,
                'open' => in_array('workspace', array_column($projects, 'visibility'), true),
                'readers' => array_values(array_unique(array_map('strval', $readers))),
                'archived' => $inProject && ! in_array(false, array_column($projects, 'archived'), true),
            ];
        }

        return ['documents' => $documents, 'gone' => array_values(array_diff($ids, $found))];
    }

    /**
     * The task and, for a root, its whole tree (a move changes who may find every one of them).
     *
     * @return list<string>
     */
    public function treeOf(string $taskId): array
    {
        return $this->db->table('tasks')->where('id', $taskId)->orWhere('root_id', $taskId)->limit(5000)->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }

    /**
     * Every task whose root is in the project (a project's visibility or name changed).
     *
     * @return list<string>
     */
    public function inProject(string $projectId): array
    {
        return $this->db->table('tasks')->whereIn('root_id', fn ($q) => $q->select('task_id')->from('project_tasks')->where('project_id', $projectId))
            ->limit(50000)->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }

    /**
     * Every task of the workspace, a page at a time (re-indexing).
     *
     * @return list<string>
     */
    public function page(string $workspaceId, ?string $after, int $size): array
    {
        return $this->db->table('tasks')->where('workspace_id', $workspaceId)->whereNull('deleted_at')
            ->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit($size)
            ->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }
}
