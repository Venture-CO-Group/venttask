<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Queries;

use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use App\Modules\Search\Domain\Fold;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Application\Queries\AsMember;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * ⌘K (spec 7.6): tasks, projects and people in my active workspace or all of them. Only from my
 * current memberships (the server computes them); the engine is asked with a token that filters on
 * visibility, and every hit is checked again against the database before it is shown.
 */
final class SearchEverything
{
    private const ENGINE_LIMIT = 20;

    private const TASKS = 8;

    private const PROJECTS = 5;

    private const PEOPLE = 5;

    public function __construct(
        private readonly SearchIndex $index,
        private readonly AsMember $member,
        private readonly TaskAccess $tasks,
        private readonly ProjectAccess $projects,
        private readonly WorkspaceMembers $members,
    ) {}

    /**
     * @param  list<array{id: string, slug: string, name: string, role: string}>  $memberships  where to look
     * @return array{tasks: list<array<string, mixed>>, projects: list<array<string, mixed>>, people: list<array<string, mixed>>}
     */
    public function handle(string $sub, array $memberships, string $query): array
    {
        $query = trim(mb_substr($query, 0, 200));
        if ($query === '' || $memberships === []) {
            return ['tasks' => [], 'projects' => [], 'people' => []];
        }
        $byId = array_column($memberships, null, 'id');
        $hits = $this->index->search($sub, array_column($memberships, 'role', 'id'), $query, self::ENGINE_LIMIT);

        // The server's word is final: what I may see right now, per workspace.
        $visible = ['tasks' => [], 'projects' => []];
        $people = [];
        $needle = Fold::text($query);
        foreach ($byId as $workspaceId => $workspace) {
            $taskIds = $this->idsIn($hits['tasks'], $workspaceId);
            $projectIds = $this->idsIn($hits['projects'], $workspaceId);
            // A task's projects as chips: only ones I may see (a task can also sit in a private one).
            foreach ($hits['tasks'] as $hit) {
                if ((string) $hit['workspace_id'] === $workspaceId) {
                    $projectIds = [...$projectIds, ...array_map(fn (array $p): string => (string) $p['id'], $hit['projects'] ?? [])];
                }
            }
            $projectIds = array_values(array_unique($projectIds));
            $this->member->run($sub, $workspaceId, function (WorkspaceContext $ctx) use ($taskIds, $projectIds, &$visible, &$people, $needle, $workspace): void {
                $visible['tasks'] = [...$visible['tasks'], ...$this->tasks->visibleIds($ctx, $taskIds)];
                $visible['projects'] = [...$visible['projects'], ...$this->projects->visibleIds($ctx, $projectIds)];
                foreach ($this->members->handle($ctx) as $person) {
                    if (count($people) < self::PEOPLE && $person['name'] !== '' && str_contains(Fold::text($person['name']), $needle)) {
                        $people[] = ['sub' => $person['sub'], 'name' => $person['name'], 'workspace' => self::label($workspace)];
                    }
                }
            });
        }
        $label = fn (array $hit): array => self::label($byId[(string) $hit['workspace_id']]);

        return [
            'tasks' => array_slice(array_values(array_map(fn (array $h): array => [
                'id' => (string) $h['id'], 'title' => (string) $h['title'], 'workspace' => $label($h),
                'project' => $this->chip($h['projects'] ?? [], $visible['projects']),
                'due_on' => $h['due_on'] ?? null, 'completed' => (bool) ($h['completed'] ?? false),
            ], array_filter($hits['tasks'], fn (array $h): bool => in_array((string) $h['id'], $visible['tasks'], true) && isset($byId[(string) $h['workspace_id']])))), 0, self::TASKS),
            'projects' => array_slice(array_values(array_map(fn (array $h): array => [
                'id' => (string) $h['id'], 'name' => (string) $h['title'], 'color' => $h['color'] ?? null, 'tasks' => (int) ($h['tasks'] ?? 0), 'workspace' => $label($h),
            ], array_filter($hits['projects'], fn (array $h): bool => in_array((string) $h['id'], $visible['projects'], true) && isset($byId[(string) $h['workspace_id']])))), 0, self::PROJECTS),
            'people' => $people,
        ];
    }

    /**
     * @param  list<array{id: string, name: string, color: string|null}>  $projects
     * @param  list<string>  $visible
     * @return array{id: string, name: string, color: string|null}|null
     */
    private function chip(array $projects, array $visible): ?array
    {
        foreach ($projects as $p) {
            if (in_array((string) $p['id'], $visible, true)) {
                return ['id' => (string) $p['id'], 'name' => (string) $p['name'], 'color' => $p['color']];
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $hits
     * @return list<string>
     */
    private function idsIn(array $hits, string $workspaceId): array
    {
        return array_values(array_map(fn (array $h): string => (string) $h['id'], array_filter($hits, fn (array $h): bool => (string) $h['workspace_id'] === $workspaceId)));
    }

    /**
     * @param  array{id: string, slug: string, name: string, role: string}  $workspace
     * @return array{id: string, slug: string, name: string}
     */
    private static function label(array $workspace): array
    {
        return ['id' => $workspace['id'], 'slug' => $workspace['slug'], 'name' => $workspace['name']];
    }
}
