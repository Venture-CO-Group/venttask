<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain\Contracts;

use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.8 (ADR-0022): what an automation rule needs from the Fields module — through the same Actions a
 * person uses (TagTasks, SetFieldValue: role, RLS, audit, outbox), never around them.
 */
interface AutomationFieldWrites
{
    /**
     * Adds one label to the task (its other labels stay); false when it already had it.
     *
     * @throws VersionConflict when $ifMatch is stale (rule 7)
     */
    public function addLabel(WorkspaceContext $context, string $taskId, string $labelId, int $ifMatch): bool;

    /**
     * Sets a custom field's value (checked against the field's type and options).
     *
     * @throws VersionConflict when $ifMatch is stale (rule 7)
     */
    public function setField(WorkspaceContext $context, string $taskId, string $fieldId, mixed $value, int $ifMatch): void;

    /** @return list<string> the live labels on the task */
    public function labelsOf(string $taskId): array;

    /**
     * Which of these labels exist (live) in the open workspace.
     *
     * @param  list<string>  $labelIds
     * @return list<string>
     */
    public function existingLabels(array $labelIds): array;

    /**
     * Which of these custom fields are the project's (live).
     *
     * @param  list<string>  $fieldIds
     * @return list<string>
     */
    public function fieldsOfProject(string $projectId, array $fieldIds): array;
}
