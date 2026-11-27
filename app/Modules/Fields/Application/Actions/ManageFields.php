<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Fields\Domain\FieldsRefused;
use App\Modules\Fields\Domain\FieldType;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A project's custom fields (spec 8.3, Figma 115:6271): project admins define up to 20, of seven
 * types; a definition can be copied to another project (never its values); deleting is undoable.
 * Where the plan has no custom fields, definitions are read-only (rule 10: nothing is deleted).
 */
final class ManageFields
{
    public const MAX_PER_PROJECT = 20;

    public const MAX_OPTIONS = 50;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly Billing $billing,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  list<array{name: string, color?: string|null}>  $options
     * @return string the new field's id
     */
    public function create(WorkspaceContext $context, string $projectId, string $name, string $type, array $options = [], bool $showOnCards = false): string
    {
        $this->requireAdmin($context, $projectId);
        $fieldType = FieldType::tryFrom($type) ?? throw ValidationException::withMessages(['type' => 'errors.field_type']);

        return $this->db->transaction(function () use ($context, $projectId, $name, $fieldType, $options, $showOnCards): string {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:fields:'.$projectId]);
            $existing = $this->db->table('custom_fields')->where('project_id', $projectId)->whereNull('deleted_at')->orderBy('position')->pluck('position')->all();
            if (count($existing) >= self::MAX_PER_PROJECT) {
                throw FieldsRefused::tooMany();
            }
            $id = (string) Str::ulid();
            $this->db->table('custom_fields')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'name' => trim($name), 'type' => $fieldType->value,
                'position' => FractionalIndex::between($existing === [] ? null : (string) end($existing), null), 'show_on_cards' => $showOnCards,
                'created_by' => $context->sub, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($fieldType->hasOptions()) {
                $this->syncOptions($context, $id, $options);
            }
            $this->changed($context, $projectId, 'field.created', $id, null, ['name' => trim($name), 'type' => $fieldType->value]);

            return $id;
        });
    }

    /**
     * @param  array{name?: string, show_on_cards?: bool, options?: list<array{id?: string|null, name: string, color?: string|null}>, after_id?: string|null}  $changes
     */
    public function update(WorkspaceContext $context, string $fieldId, array $changes): void
    {
        $field = $this->find($fieldId);
        $this->requireAdmin($context, (string) $field->project_id);
        $this->db->transaction(function () use ($context, $field, $fieldId, $changes): void {
            $set = [];
            if (isset($changes['name'])) {
                $set['name'] = trim($changes['name']);
            }
            if (array_key_exists('show_on_cards', $changes)) {
                $set['show_on_cards'] = (bool) $changes['show_on_cards'];
            }
            if (array_key_exists('after_id', $changes)) {
                $rows = $this->db->table('custom_fields')->where('project_id', $field->project_id)->whereNull('deleted_at')->where('id', '!=', $fieldId)->orderBy('position')->get(['id', 'position'])->values();
                $index = $changes['after_id'] === null ? -1 : $rows->search(fn (object $r): bool => trim((string) $r->id) === $changes['after_id']);
                if ($index === false) {
                    throw ValidationException::withMessages(['after_id' => 'errors.validation_failed']);
                }
                $set['position'] = FractionalIndex::between($index < 0 ? null : (string) $rows[$index]->position, isset($rows[$index + 1]) ? (string) $rows[$index + 1]->position : null);
            }
            if ($set !== []) {
                $this->db->table('custom_fields')->where('id', $fieldId)->update([...$set, 'updated_at' => now()]);
            }
            if (isset($changes['options']) && FieldType::from((string) $field->type)->hasOptions()) {
                $this->syncOptions($context, $fieldId, $changes['options']);
            }
            $this->changed($context, (string) $field->project_id, 'field.updated', $fieldId, ['name' => $field->name], array_diff_key($set, ['position' => 1]));
        });
    }

    public function delete(WorkspaceContext $context, string $fieldId): IssuedUndo
    {
        $field = $this->find($fieldId);
        $this->requireAdmin($context, (string) $field->project_id);
        $this->db->table('custom_fields')->where('id', $fieldId)->update(['deleted_at' => now()]);
        $this->changed($context, (string) $field->project_id, 'field.deleted', $fieldId, ['name' => $field->name], null);

        return $this->undo->issue(RestoreField::class, ['field_id' => $fieldId]);
    }

    public function restore(WorkspaceContext $context, string $fieldId): void
    {
        $field = $this->db->table('custom_fields')->where('id', $fieldId)->whereNotNull('deleted_at')->first();
        if ($field === null) {
            return;
        }
        $this->requireAdmin($context, (string) $field->project_id);
        if ($this->db->table('custom_fields')->where('project_id', $field->project_id)->whereNull('deleted_at')->count() >= self::MAX_PER_PROJECT) {
            throw FieldsRefused::tooMany();
        }
        $this->db->table('custom_fields')->where('id', $fieldId)->update(['deleted_at' => null]);
        $this->changed($context, (string) $field->project_id, 'field.restored', $fieldId, null, ['name' => $field->name]);
    }

    /** The definition (name, type, options) into another project I administer — never the values. */
    public function copy(WorkspaceContext $context, string $fieldId, string $toProjectId): string
    {
        $field = $this->find($fieldId);
        if ($this->projects->roleFor($context, (string) $field->project_id) === null) {
            throw new ResourceNotFound;
        }
        $options = $this->db->table('custom_field_options')->where('field_id', $fieldId)->whereNull('deleted_at')->orderBy('position')->get(['name', 'color'])
            ->map(fn (object $o): array => ['name' => (string) $o->name, 'color' => (string) $o->color])->all();

        return $this->create($context, $toProjectId, (string) $field->name, (string) $field->type, $options, (bool) $field->show_on_cards);
    }

    /** @param  list<array{id?: string|null, name: string, color?: string|null}>  $options  the whole new list, in order */
    private function syncOptions(WorkspaceContext $context, string $fieldId, array $options): void
    {
        if (count($options) > self::MAX_OPTIONS) {
            throw ValidationException::withMessages(['options' => 'errors.field_options_count']);
        }
        $existing = $this->db->table('custom_field_options')->where('field_id', $fieldId)->whereNull('deleted_at')->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
        $kept = [];
        foreach (array_values($options) as $index => $option) {
            $row = ['name' => trim($option['name']), 'color' => (string) ($option['color'] ?? 'task'), 'position' => FractionalIndex::nth($index), 'updated_at' => now()];
            $id = isset($option['id']) && in_array($option['id'], $existing, true) ? $option['id'] : null;
            if ($id !== null) {
                $this->db->table('custom_field_options')->where('id', $id)->update($row);
            } else {
                $id = (string) Str::ulid();
                $this->db->table('custom_field_options')->insert([...$row, 'id' => $id, 'workspace_id' => $context->workspaceId, 'field_id' => $fieldId, 'created_at' => now()]);
            }
            $kept[] = $id;
        }
        // A removed option disappears from the pickers; the values that used it are cleared with it.
        $gone = array_diff($existing, $kept);
        if ($gone !== []) {
            $this->db->table('task_field_values')->whereIn('option_id', $gone)->delete();
            $this->db->table('custom_field_options')->whereIn('id', $gone)->update(['deleted_at' => now()]);
        }
    }

    /** 404 unless the field exists in a project the person can see — asked before any validation. */
    public function requireVisible(WorkspaceContext $context, string $fieldId): void
    {
        if ($this->projects->roleFor($context, trim((string) $this->find($fieldId)->project_id)) === null) {
            throw new ResourceNotFound;
        }
    }

    private function find(string $fieldId): object
    {
        return $this->db->table('custom_fields')->where('id', $fieldId)->whereNull('deleted_at')->first() ?? throw new ResourceNotFound;
    }

    private function requireAdmin(WorkspaceContext $context, string $projectId): void
    {
        $role = $this->projects->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }
        if (! $this->billing->entitlementsFor((string) $context->workspaceId)->enabled('custom_fields.enabled')) {
            throw FieldsRefused::notInPlan();
        }
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function changed(WorkspaceContext $context, string $projectId, string $action, string $fieldId, ?array $before, ?array $after): void
    {
        $this->audit->record($action, $context->workspaceId, 'custom_field', $fieldId, $before, $after, $context->sub);
        $this->outbox->record(new ProjectChanged('fields', (string) $context->workspaceId, $projectId, $context->sub));
    }
}
