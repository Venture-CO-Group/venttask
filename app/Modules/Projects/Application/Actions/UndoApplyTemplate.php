<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Fields\Domain\Contracts\TemplateFields;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Contracts\TemplateTaskWriter;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Tasks\Domain\UndoConflict;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * The Undo of applying a template (rule 4): the new project goes to the trash (restorable for its
 * retention), or the applied task tree does — unless one of its tasks was changed since (409, like
 * the Undo of a duplicate). The labels the template made go too.
 */
final class UndoApplyTemplate implements Undoable
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly DeleteProject $delete,
        private readonly TemplateTaskWriter $tasks,
        private readonly TemplateFields $fields,
        private readonly ProjectAccess $access,
        private readonly Outbox $outbox,
    ) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->db->transaction(function () use ($payload, $context): void {
            $projectId = (string) $payload['project_id'];
            $labels = array_values(array_map('strval', (array) ($payload['labels'] ?? [])));
            if ($payload['kind'] === 'project') {
                $this->delete->handle($context, $projectId); // checks again that this person still administers it
                $this->fields->forget($context, $labels);

                return;
            }

            $role = $this->access->roleFor($context, $projectId);
            if ($role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            $ids = array_values(array_map('strval', (array) $payload['tasks']));
            foreach ($this->tasks->versions($ids) as $version) {
                if ($version !== 1) {
                    throw new UndoConflict;
                }
            }
            $this->tasks->trash($context, $ids, (string) Str::ulid());
            $this->fields->forget($context, $labels);
            $this->outbox->record(new ProjectChanged('templated', (string) $context->workspaceId, $projectId, $context->sub));
        });
    }
}
