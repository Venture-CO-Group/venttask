<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.6 E1, E2: what the search index knows about project docs and posts — call inside the
 * workspace's scope. Each carries its project's visibility and members, so the search token
 * filters exactly as for the project (rule 2: private with the project). Index ids: "d-<doc>",
 * "p-<post>".
 */
final class PageSearchDocuments
{
    private const TEXT = 4000;

    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @param  list<string>  $docIds
     * @param  list<string>  $postIds
     * @return array{documents: list<array<string, mixed>>, gone: list<string>} gone: index ids to delete
     */
    public function forIds(array $docIds, array $postIds): array
    {
        $documents = [];
        if ($docIds !== []) {
            foreach ($this->rows('project_docs', 'title', $docIds) as $row) {
                $documents[] = self::document('doc', $row, (string) $row->title);
            }
        }
        if ($postIds !== []) {
            foreach ($this->rows('project_posts', "''", $postIds) as $row) {
                $documents[] = self::document('post', $row, mb_strimwidth(trim(preg_replace('/\s+/u', ' ', (string) $row->body_text) ?? ''), 0, 120, '…'));
            }
        }
        $wanted = [...array_map(fn (string $id): string => "d-{$id}", $docIds), ...array_map(fn (string $id): string => "p-{$id}", $postIds)];

        return ['documents' => $documents, 'gone' => array_values(array_diff($wanted, array_column($documents, 'id')))];
    }

    /** @return array{docs: list<string>, posts: list<string>} every doc and post of a project (its visibility changed) */
    public function ofProject(string $projectId): array
    {
        $ids = fn (string $table): array => $this->db->table($table)->where('project_id', $projectId)->pluck('id')->map(fn ($id): string => trim((string) $id))->all();

        return ['docs' => $ids('project_docs'), 'posts' => $ids('project_posts')];
    }

    /** @return list<string> a page of the workspace's doc or post ids (search:reindex) */
    public function page(string $table, string $workspaceId, ?string $after, int $size): array
    {
        return $this->db->table($table)->where('workspace_id', $workspaceId)
            ->when($after !== null, fn ($q) => $q->where('id', '>', $after))->orderBy('id')->limit($size)
            ->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }

    /**
     * Of these index hits, the ones still live (the caller checks the project's visibility).
     *
     * @param  list<string>  $indexIds
     * @return list<string>
     */
    public function live(array $indexIds): array
    {
        $docs = array_values(array_filter(array_map(fn (string $id): ?string => str_starts_with($id, 'd-') ? substr($id, 2) : null, $indexIds)));
        $posts = array_values(array_filter(array_map(fn (string $id): ?string => str_starts_with($id, 'p-') ? substr($id, 2) : null, $indexIds)));
        $live = fn (string $table, array $ids, string $prefix): array => $ids === [] ? [] : $this->db->table($table)->whereIn('id', $ids)->whereNull('deleted_at')
            ->pluck('id')->map(fn ($id): string => $prefix.trim((string) $id))->all();

        return [...$live('project_docs', $docs, 'd-'), ...$live('project_posts', $posts, 'p-')];
    }

    /**
     * @param  list<string>  $ids
     * @return list<object>
     */
    private function rows(string $table, string $title, array $ids): array
    {
        return $this->db->select(
            "select x.id, x.workspace_id, x.project_id, {$title} as title, x.body_text, p.name as project_name, p.visibility, p.archived_at,
                    coalesce((select json_agg(pm.sub) from project_members pm where pm.project_id = p.id), '[]') as members
               from {$table} x join projects p on p.id = x.project_id and p.deleted_at is null
              where x.id = any(?::char(26)[]) and x.deleted_at is null",
            ['{'.implode(',', $ids).'}'],
        );
    }

    /** @return array<string, mixed> */
    private static function document(string $kind, object $row, string $title): array
    {
        return [
            'id' => ($kind === 'doc' ? 'd-' : 'p-').trim((string) $row->id),
            'kind' => $kind,
            'ref_id' => trim((string) $row->id),
            'workspace_id' => trim((string) $row->workspace_id),
            'project_id' => trim((string) $row->project_id),
            'project_name' => (string) $row->project_name,
            'title' => $title,
            'text' => mb_substr((string) $row->body_text, 0, self::TEXT),
            'open' => $row->visibility === 'workspace',
            'readers' => array_values(array_map('strval', json_decode((string) $row->members, true) ?: [])),
            'archived' => $row->archived_at !== null,
        ];
    }
}
