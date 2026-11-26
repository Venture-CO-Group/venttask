<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Projects\Domain\Models\Project;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Pagination\CursorPaginator;

/** The projects this user can see, oldest first, cursor-paginated (spec 17). */
final class ListProjects
{
    public function __construct(private readonly ProjectAccess $access) {}

    /** @return CursorPaginator<int, Project> */
    public function handle(WorkspaceContext $context, int $perPage = 100, bool $archived = false): CursorPaginator
    {
        // Visibility: the model's default scope (VisibleProjectsScope).
        return Project::query()
            ->when(! $archived, fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('created_at')->orderBy('id')
            ->cursorPaginate($perPage);
    }

    /** @return list<array{id: string, name: string, deleted_at: string|null, deleted_by: string|null}> trashed projects the user may restore (project admins) */
    public function trashed(WorkspaceContext $context): array
    {
        // The permission is part of the query: no per-row check, and the limit counts only restorable ones.
        [$sql, $bindings] = $this->access->manageableSql($context);
        $restorable = Project::onlyTrashed()->whereRaw($sql, $bindings)->orderByDesc('deleted_at')->orderBy('id')->limit(500)->get()->all();

        return array_values(array_map(fn (Project $p): array => [
            'id' => $p->id, 'name' => $p->name, 'deleted_at' => $p->deleted_at?->utc()->toIso8601ZuluString(), 'deleted_by' => $p->deleted_by,
        ], $restorable));
    }
}
