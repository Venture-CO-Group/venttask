<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * What the search index knows about projects (spec 7.6, M2.5) — call inside the workspace's scope:
 * its name, and who may find it (visibility + members), so the search token filters first.
 */
final class ProjectSearchDocuments
{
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
            "select p.id, p.workspace_id, p.name, p.color, p.visibility, p.archived_at,
                    coalesce((select json_agg(pm.sub) from project_members pm where pm.project_id = p.id), '[]') as members,
                    (select count(*) from project_tasks pt join tasks t on t.id = pt.task_id and t.deleted_at is null where pt.project_id = p.id) as tasks
             from projects p where p.id = any(?::char(26)[]) and p.deleted_at is null",
            ['{'.implode(',', $ids).'}'],
        );
        $documents = array_map(fn (object $row): array => [
            'id' => trim((string) $row->id),
            'workspace_id' => trim((string) $row->workspace_id),
            'title' => (string) $row->name,
            'color' => $row->color,
            'tasks' => (int) $row->tasks,
            'open' => $row->visibility === 'workspace',
            'readers' => array_values(array_map('strval', json_decode((string) $row->members, true) ?: [])),
            'archived' => $row->archived_at !== null,
        ], $rows);

        return ['documents' => $documents, 'gone' => array_values(array_diff($ids, array_column($documents, 'id')))];
    }

    /** @return list<string> */
    public function page(string $workspaceId, ?string $after, int $size): array
    {
        return $this->db->table('projects')->where('workspace_id', $workspaceId)->whereNull('deleted_at')
            ->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit($size)
            ->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }
}
