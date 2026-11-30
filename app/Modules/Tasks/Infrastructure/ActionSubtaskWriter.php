<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Infrastructure;

use App\Modules\Platform\Domain\RichText;
use App\Modules\Tasks\Application\Actions\CreateTask;
use App\Modules\Tasks\Domain\Contracts\SubtaskWriter;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** SubtaskWriter through CreateTask (its permission and placement rules), then the description. */
final class ActionSubtaskWriter implements SubtaskWriter
{
    public function __construct(private readonly CreateTask $tasks, private readonly ConnectionInterface $db) {}

    public function create(WorkspaceContext $context, string $parentId, string $title, ?array $description): array
    {
        return $this->db->transaction(function () use ($context, $parentId, $title, $description): array {
            $task = $this->tasks->handle($context, ['parent_id' => $parentId, 'title' => $title]);
            if ($description !== null) {
                $clean = RichText::clean($description, null, true, $context->workspaceId);
                $this->db->table('tasks')->where('id', $task->id)->update(['description' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'description_text' => $clean->text]);
            }

            return ['id' => $task->id, 'title' => $task->title];
        });
    }
}
