<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * Writes for an import run (spec 11, rule 8): projects and their sections as the source has them,
 * quietly — no per-change notification. Called inside the run's transaction and scope.
 */
interface ProjectImports
{
    /** A new project, its creator its admin (spec 5.2); a ProjectChanged('created') tells the others. */
    public function create(WorkspaceContext $context, string $name, string $visibility, string $description = ''): string;

    /** The project is there (not deleted, not in the trash). */
    public function exists(string $projectId): bool;

    public function isPrivate(string $projectId): bool;

    /** Whether the person may write into this existing project (project admin). */
    public function canImportInto(WorkspaceContext $context, string $projectId): bool;

    /**
     * The sections by name: existing ones reused (case-insensitive), the rest added at the end in
     * the given order.
     *
     * @param  list<string>  $names
     * @return array{0: array<string, string>, 1: list<string>} name → section id, and the ids created now
     */
    public function sections(WorkspaceContext $context, string $projectId, array $names): array;

    /**
     * Undo of a run: the projects it created go to the trash (restorable for its retention).
     *
     * @param  list<string>  $projectIds
     */
    public function trash(WorkspaceContext $context, array $projectIds): void;
}
