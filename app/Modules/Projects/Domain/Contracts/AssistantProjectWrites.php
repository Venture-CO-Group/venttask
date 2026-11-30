<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.9 (ADR-0016): what the AI assistant's Apply needs from the Projects module — through the same
 * Actions a person uses (policies, RLS, audit), never around them. Called inside the plan's one
 * transaction; every refusal is the Action's own (ResourceNotFound, Forbidden, validation).
 */
interface AssistantProjectWrites
{
    /** Whether this person may create a project in the open workspace (spec 5.3). */
    public function canCreateProject(WorkspaceContext $context): bool;

    /**
     * A new project — empty, or from a template the person can use (a saved project template's id or
     * "starter:{key}") with its day offsets counted from $startOn (Y-m-d; null = today).
     *
     * @return string the new project's id
     */
    public function createProject(WorkspaceContext $context, string $name, ?string $templateId, ?string $startOn, string $locale): string;

    /** Whether this person manages the project's sections (project admin). */
    public function canManageSections(WorkspaceContext $context, string $projectId): bool;

    /**
     * A section at the end of the project, or the existing one with that name (case-insensitive).
     *
     * @return array{0: string, 1: bool} its id, and whether it was created now
     */
    public function section(WorkspaceContext $context, string $projectId, string $name): array;

    /** The section's id when it is (still) one of the project's, by name (case-insensitive). */
    public function sectionNamed(string $projectId, string $name): ?string;

    /**
     * A task template at the top of a section of the project (its task and subtasks).
     *
     * @return string the new task's id
     */
    public function applyTaskTemplate(WorkspaceContext $context, string $projectId, string $templateId, ?string $sectionId): string;

    /**
     * The templates this person may use, by kind: their id (or "starter:{key}") and name.
     *
     * @return list<array{id: string, kind: string, name: string}>
     */
    public function templates(WorkspaceContext $context, string $locale): array;

    /** Whether the template exists for this person and is of this kind ("project" | "task"). */
    public function templateUsable(WorkspaceContext $context, string $templateId, string $kind): bool;

    /**
     * Undo of a plan: the projects it created go to the trash (restorable for its retention).
     *
     * @param  list<string>  $projectIds
     */
    public function trashProjects(WorkspaceContext $context, array $projectIds): void;

    /**
     * Undo of a plan: the sections it created in existing projects go, once nothing live is in them
     * (the plan's own tasks are in the trash by then; they come back without a section).
     *
     * @param  list<string>  $sectionIds
     */
    public function dropSections(WorkspaceContext $context, array $sectionIds): void;
}
