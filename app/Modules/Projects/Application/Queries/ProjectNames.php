<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** Names for chips (a task's "Project · Section"); the caller passes visible ids only. */
final class ProjectNames
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @param  list<string>  $projectIds
     * @param  list<string>  $sectionIds
     * @return array{projects: array<string, array{name: string, color: string|null}>, sections: array<string, string>}
     */
    public function of(array $projectIds, array $sectionIds): array
    {
        $projects = $projectIds === [] ? [] : $this->db->table('projects')->whereIn('id', $projectIds)->get(['id', 'name', 'color'])
            ->mapWithKeys(fn (object $p): array => [(string) $p->id => ['name' => (string) $p->name, 'color' => $p->color]])->all();
        $sections = $sectionIds === [] ? [] : $this->db->table('sections')->whereIn('id', $sectionIds)->pluck('name', 'id')
            ->map(fn ($n): string => (string) $n)->all();

        return ['projects' => $projects, 'sections' => $sections];
    }

    /**
     * M6.7 E5: the names that may stand on a lock screen — workspace-visible projects only, never a
     * private one's (the caller passes ids the reader may see).
     *
     * @param  list<string>  $projectIds
     * @return array<string, string> id → name
     */
    public function shareable(array $projectIds): array
    {
        return $projectIds === [] ? [] : $this->db->table('projects')->whereIn('id', $projectIds)->where('visibility', 'workspace')
            ->pluck('name', 'id')->map(fn ($n): string => (string) $n)->all();
    }
}
