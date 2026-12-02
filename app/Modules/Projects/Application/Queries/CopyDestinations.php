<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.13 (Figma 167:26646 dev note 1): where a task copied in from another workspace may go — the
 * live, not archived projects the person sees here, whether they may add a task (editor and up;
 * the others are listed as "View only") and their sections. Two queries for any number of projects.
 */
final class CopyDestinations
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
    ) {}

    /** @return list<array{id: string, name: string, can_add: bool, sections: list<array{id: string, name: string}>}> */
    public function handle(WorkspaceContext $context): array
    {
        [$sql, $bindings] = $this->access->visibleSql($context, 'p');
        $projects = $this->db->select(
            "select p.id, p.name from projects p where p.archived_at is null and {$sql} order by lower(p.name), p.id",
            $bindings,
        );
        $ids = array_map(fn (object $p): string => trim((string) $p->id), $projects);
        if ($ids === []) {
            return [];
        }
        $roles = $this->access->rolesFor($context, $ids);
        $sections = [];
        foreach ($this->db->table('sections')->whereIn('project_id', $ids)->orderBy('position')->orderBy('id')->get(['id', 'project_id', 'name']) as $s) {
            $sections[trim((string) $s->project_id)][] = ['id' => trim((string) $s->id), 'name' => (string) $s->name];
        }

        return array_map(fn (object $p): array => [
            'id' => $id = trim((string) $p->id),
            'name' => (string) $p->name,
            'can_add' => isset($roles[$id]) && $roles[$id]->canEditTasks(),
            'sections' => $sections[$id] ?? [],
        ], $projects);
    }
}
