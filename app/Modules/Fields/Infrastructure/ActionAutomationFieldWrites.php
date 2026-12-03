<?php

declare(strict_types=1);

namespace App\Modules\Fields\Infrastructure;

use App\Modules\Fields\Application\Actions\SetFieldValue;
use App\Modules\Fields\Application\Actions\TagTasks;
use App\Modules\Fields\Domain\Contracts\AutomationFieldWrites;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** AutomationFieldWrites through TagTasks and SetFieldValue (the person's own path). */
final class ActionAutomationFieldWrites implements AutomationFieldWrites
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TagTasks $tags,
        private readonly SetFieldValue $values,
    ) {}

    public function addLabel(WorkspaceContext $context, string $taskId, string $labelId, int $ifMatch): bool
    {
        $had = $this->labelsOf($taskId);
        if (in_array($labelId, $had, true)) {
            return false;
        }
        $this->tags->set($context, $taskId, [...$had, $labelId], $ifMatch);

        return true;
    }

    public function setField(WorkspaceContext $context, string $taskId, string $fieldId, mixed $value, int $ifMatch): void
    {
        $this->values->handle($context, $taskId, $fieldId, $value, $ifMatch);
    }

    public function labelsOf(string $taskId): array
    {
        return $this->db->table('task_labels as tl')->join('labels as l', 'l.id', '=', 'tl.label_id')
            ->where('tl.task_id', $taskId)->whereNull('l.deleted_at')->orderBy('l.id')
            ->pluck('l.id')->map(fn ($id): string => trim((string) $id))->all();
    }

    public function existingLabels(array $labelIds): array
    {
        return $labelIds === [] ? [] : $this->db->table('labels')->whereIn('id', $labelIds)->whereNull('deleted_at')
            ->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }

    public function fieldsOfProject(string $projectId, array $fieldIds): array
    {
        return $fieldIds === [] ? [] : $this->db->table('custom_fields')->where('project_id', $projectId)->whereIn('id', $fieldIds)->whereNull('deleted_at')
            ->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }
}
