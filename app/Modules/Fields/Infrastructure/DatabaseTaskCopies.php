<?php

declare(strict_types=1);

namespace App\Modules\Fields\Infrastructure;

use App\Modules\Fields\Domain\Contracts\TaskCopies;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseTaskCopies implements TaskCopies
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function copy(WorkspaceContext $context, string $fromTaskId, string $toTaskId, array $projectIds): void
    {
        $labels = $this->db->table('task_labels')->where('task_id', $fromTaskId)->pluck('label_id')->all();
        foreach ($labels as $label) {
            $this->db->table('task_labels')->insertOrIgnore(['id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $toTaskId, 'label_id' => $label, 'created_at' => now()]);
        }
        if ($projectIds === []) {
            return;
        }
        $values = $this->db->table('task_field_values')->join('custom_fields', 'custom_fields.id', '=', 'task_field_values.field_id')
            ->where('task_field_values.task_id', $fromTaskId)->whereIn('custom_fields.project_id', $projectIds)->whereNull('custom_fields.deleted_at')
            ->get(['task_field_values.field_id', 'value_text', 'value_number', 'value_date', 'value_bool', 'value_sub', 'option_id']);
        foreach ($values as $v) {
            $this->db->table('task_field_values')->insert([
                'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $toTaskId, 'field_id' => $v->field_id,
                'value_text' => $v->value_text, 'value_number' => $v->value_number, 'value_date' => $v->value_date, 'value_bool' => $v->value_bool,
                'value_sub' => $v->value_sub, 'option_id' => $v->option_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
