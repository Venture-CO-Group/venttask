<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Collaboration\Domain\Contracts\ActivityLog;
use App\Modules\Fields\Domain\Events\TaskFieldsChanged;
use App\Modules\Fields\Domain\FieldsRefused;
use App\Modules\Fields\Domain\FieldType;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskIds;
use App\Modules\Tasks\Domain\Contracts\TaskVersions;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One custom field's value on one task (spec 8.3): typed, validated against the field's type and
 * options, stored in typed columns. Whoever may edit the task sets it; null clears it.
 */
final class SetFieldValue
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly TaskIds $taskIds,
        private readonly ProjectAccess $projects,
        private readonly MembershipRole $members,
        private readonly ProfileNames $names,
        private readonly Billing $billing,
        private readonly ActivityLog $activities,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly TaskVersions $versions,
    ) {}

    /**
     * Rule 7 (M6.3): with If-Match a stale version is 409 with the task as it is now; the write
     * bumps the task's version.
     *
     * @return array{value: mixed, version: int} the stored value, as the API shows it, and the task's new version
     */
    public function handle(WorkspaceContext $context, string $taskId, string $fieldId, mixed $value, ?int $ifMatch = null): array
    {
        $role = $this->tasks->roleForId($context, $taskId);
        $field = $this->db->table('custom_fields')->where('id', $fieldId)->whereNull('deleted_at')->first();
        // The field must belong to one of the task's projects — and to one the person can see: a task
        // may also sit in a project hidden from them, whose fields are not theirs to write.
        if ($role === null || $field === null || ! in_array(trim((string) $field->project_id), $this->taskIds->projectsOf($taskId), true)
            || $this->projects->roleFor($context, trim((string) $field->project_id)) === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canEditTasks()) {
            throw new Forbidden;
        }
        if (! $this->billing->entitlementsFor((string) $context->workspaceId)->enabled('custom_fields.enabled')) {
            throw FieldsRefused::notInPlan();
        }
        $type = FieldType::from((string) $field->type);
        [$rows, $shown, $said] = $this->normalise($context, $type, $fieldId, $value);

        return $this->db->transaction(function () use ($context, $taskId, $fieldId, $field, $rows, $shown, $said, $ifMatch): array {
            $this->versions->lock($context, $taskId, $ifMatch);
            $this->db->table('task_field_values')->where('task_id', $taskId)->where('field_id', $fieldId)->delete();
            foreach ($rows as $row) {
                $this->db->table('task_field_values')->insert([
                    'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'field_id' => $fieldId,
                    'value_text' => null, 'value_number' => null, 'value_date' => null, 'value_bool' => null, 'value_sub' => null, 'option_id' => null,
                    ...$row, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->activities->record($context, $taskId, 'field', null, ['field' => (string) $field->name, 'value' => $said]);
            $this->audit->record('task.field_set', $context->workspaceId, 'task', $taskId, null, ['field_id' => $fieldId], $context->sub);
            $this->outbox->record(new TaskFieldsChanged('field', (string) $context->workspaceId, $taskId, $context->sub));

            return ['value' => $shown, 'version' => $this->versions->bump($taskId)];
        });
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: mixed, 2: string|null} rows to store, the API value, the timeline's words
     */
    private function normalise(WorkspaceContext $context, FieldType $type, string $fieldId, mixed $value): array
    {
        $bad = fn () => ValidationException::withMessages(['value' => 'errors.field_value']);
        if ($value === null || $value === '' || $value === []) {
            return [[], $type === FieldType::MultiSelect ? [] : ($type === FieldType::Checkbox ? false : null), null];
        }
        switch ($type) {
            case FieldType::Text:
                if (! is_string($value) || mb_strlen($value) > 2000) {
                    throw $bad();
                }

                return [[['value_text' => $value]], $value, mb_strimwidth($value, 0, 80, '…')];
            case FieldType::Number:
                if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                    throw $bad();
                }
                $number = (float) $value;
                if (abs($number) > 99999999999999) {
                    throw $bad();
                }

                return [[['value_number' => $number]], $number, rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.')];
            case FieldType::Date:
                $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
                if ($date === false || $date->format('Y-m-d') !== $value) {
                    throw $bad();
                }

                return [[['value_date' => $value]], $value, $value];
            case FieldType::Checkbox:
                if (! is_bool($value)) {
                    throw $bad();
                }

                return [$value ? [['value_bool' => true]] : [], $value, $value ? '✓' : null];
            case FieldType::Person:
                if (! is_string($value) || $this->members->of($value, (string) $context->workspaceId) === null) {
                    throw $bad();
                }

                return [[['value_sub' => $value]], $value, $this->names->of([$value])[$value] ?? ''];
            case FieldType::Select:
            case FieldType::MultiSelect:
                $ids = $type === FieldType::Select ? [$value] : $value;
                if (! is_array($ids) || $ids !== array_filter($ids, 'is_string')) {
                    throw $bad();
                }
                $ids = array_values(array_unique($ids));
                $options = $this->db->table('custom_field_options')->where('field_id', $fieldId)->whereNull('deleted_at')->whereIn('id', $ids)->orderBy('position')->get(['id', 'name']);
                if ($options->count() !== count($ids)) {
                    throw $bad();
                }
                $rows = $options->map(fn (object $o): array => ['option_id' => trim((string) $o->id)])->all();

                return [$rows, $type === FieldType::Select ? $ids[0] : array_column($rows, 'option_id'), $options->pluck('name')->implode(', ')];
        }
    }
}
