<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Fields\Domain\FieldsRefused;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Labels (spec 4, 5.3; Figma 116:6362): the workspace's own, coloured; owners, admins and members
 * manage them, guests do not. Deleting takes the label off its tasks (undoable — the tasks stay);
 * two labels can be merged into one.
 */
final class ManageLabels
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
    ) {}

    /** @return array{id: string, name: string, color: string} */
    public function create(WorkspaceContext $context, string $name, string $color): array
    {
        $this->requireManager($context);
        $name = trim($name);
        $this->requireFreeName($name, null);
        $id = (string) Str::ulid();
        $this->db->table('labels')->insert(['id' => $id, 'workspace_id' => $context->workspaceId, 'name' => $name, 'color' => $color, 'created_by' => $context->sub, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('label.created', $context->workspaceId, 'label', $id, null, ['name' => $name, 'color' => $color], $context->sub);

        return ['id' => $id, 'name' => $name, 'color' => $color];
    }

    /** @param  array{name?: string, color?: string}  $changes */
    public function update(WorkspaceContext $context, string $labelId, array $changes): void
    {
        $this->requireManager($context);
        $label = $this->find($labelId);
        if (isset($changes['name'])) {
            $changes['name'] = trim($changes['name']);
            $this->requireFreeName($changes['name'], $labelId);
        }
        $changes = array_intersect_key($changes, array_flip(['name', 'color']));
        if ($changes === []) {
            return;
        }
        $this->db->table('labels')->where('id', $labelId)->update([...$changes, 'updated_at' => now()]);
        $this->audit->record('label.updated', $context->workspaceId, 'label', $labelId, ['name' => $label->name, 'color' => $label->color], $changes, $context->sub);
    }

    public function delete(WorkspaceContext $context, string $labelId): IssuedUndo
    {
        $this->requireManager($context);
        $this->find($labelId);
        $this->db->table('labels')->where('id', $labelId)->update(['deleted_at' => now()]);
        $this->audit->record('label.deleted', $context->workspaceId, 'label', $labelId, null, null, $context->sub);

        return $this->undo->issue(RestoreLabel::class, ['label_id' => $labelId]);
    }

    public function restore(WorkspaceContext $context, string $labelId): void
    {
        $this->requireManager($context);
        $label = $this->db->table('labels')->where('id', $labelId)->whereNotNull('deleted_at')->first();
        if ($label === null) {
            return;
        }
        $this->requireFreeName((string) $label->name, $labelId);
        $this->db->table('labels')->where('id', $labelId)->update(['deleted_at' => null]);
        $this->audit->record('label.restored', $context->workspaceId, 'label', $labelId, null, null, $context->sub);
    }

    /** Every task of $from gets $into; $from is gone. @return int tasks moved */
    public function merge(WorkspaceContext $context, string $fromId, string $intoId): int
    {
        $this->requireManager($context);
        $this->find($fromId);
        if (strlen($intoId) !== 26) {
            throw ValidationException::withMessages(['into' => 'errors.labels_unknown']);
        }
        if ($fromId === $intoId) {
            throw new ResourceNotFound;
        }
        $this->find($intoId);

        return $this->db->transaction(function () use ($context, $fromId, $intoId): int {
            $already = $this->db->table('task_labels')->where('label_id', $intoId)->pluck('task_id')->all();
            $tasks = $this->db->table('task_labels')->where('label_id', $fromId)->whereNotIn('task_id', $already)->pluck('task_id')->all();
            foreach (array_chunk($tasks, 500) as $chunk) {
                $this->db->table('task_labels')->insert(array_map(fn ($taskId): array => [
                    'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $taskId, 'label_id' => $intoId, 'created_at' => now(),
                ], $chunk));
            }
            $moved = count($tasks);
            $this->db->table('task_labels')->where('label_id', $fromId)->delete();
            $this->db->table('labels')->where('id', $fromId)->update(['deleted_at' => now()]);
            $this->audit->record('label.merged', $context->workspaceId, 'label', $fromId, null, ['into' => $intoId, 'tasks' => $moved], $context->sub);

            return $moved;
        });
    }

    private function find(string $labelId): object
    {
        return $this->db->table('labels')->where('id', $labelId)->whereNull('deleted_at')->first() ?? throw new ResourceNotFound;
    }

    private function requireFreeName(string $name, ?string $exceptId): void
    {
        $taken = $this->db->table('labels')->whereNull('deleted_at')->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($taken) {
            throw FieldsRefused::nameTaken();
        }
    }

    /** spec 5.3: owners, admins and members manage labels; guests do not. */
    private function requireManager(WorkspaceContext $context): void
    {
        if (! in_array($context->role, ['owner', 'admin', 'member'], true)) {
            throw new Forbidden;
        }
    }
}
