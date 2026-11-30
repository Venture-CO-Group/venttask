<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\Contracts\AssistantProjectWrites;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.9 (rule 4, Figma 148:25288 pin 2): one Undo for a whole applied AI plan. The changed tasks go
 * back to exactly what the plan changed — all or nothing, and not at all if anyone changed one of
 * them since (409, the bulk Undo's rule: nobody's later work is overwritten); the tasks it created
 * go to the trash (restorable), then the sections it added to existing projects, then the projects
 * it created (to the trash with everything in them). Permissions are checked again by every Action.
 */
final class UndoAssistantPlan implements Undoable
{
    public function __construct(
        private readonly TaskWrites $writes,
        private readonly UndoBulkTasks $changes,
        private readonly DeleteTask $delete,
        private readonly AssistantProjectWrites $projects,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->writes->db->transaction(function () use ($payload, $context): void {
            $changes = array_values((array) ($payload['changes'] ?? []));
            if ($changes !== []) {
                $this->changes->undo(['action' => 'assistant', 'items' => $changes], $context);
            }
            foreach (array_reverse(array_map('strval', (array) ($payload['tasks'] ?? []))) as $taskId) {
                try {
                    $this->delete->trash($context, $taskId);
                } catch (ResourceNotFound) {
                    // already in the trash (with its parent) or gone: nothing to take back
                }
            }
            $this->projects->dropSections($context, array_map('strval', (array) ($payload['sections'] ?? [])));
            foreach (array_reverse(array_map('strval', (array) ($payload['projects'] ?? []))) as $projectId) {
                try {
                    $this->projects->trashProjects($context, [$projectId]);
                } catch (ResourceNotFound) {
                    // already in the trash
                }
            }
            if (is_string($payload['request_id'] ?? null)) {
                $this->writes->db->table('ai_requests')->where('id', $payload['request_id'])->update(['status' => 'undone', 'updated_at' => now()]);
            }
        });
    }
}
