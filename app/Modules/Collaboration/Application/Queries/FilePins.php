<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Collaboration\Application\Actions\ProofPins;
use App\Modules\Files\Application\Queries\TaskFiles;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.6 E4: an image's pins with their threads, as the lightbox shows them (Figma 145:24140) —
 * for whoever sees the file's task (404 otherwise). A subtask's title only while it can be seen.
 */
final class FilePins
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskFiles $files,
        private readonly TaskAccess $tasks,
        private readonly ProfileNames $names,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array{proofable: bool, can_pin: bool}} */
    public function handle(WorkspaceContext $context, string $fileId): array
    {
        $file = $this->files->image($fileId);
        $role = $file === null ? null : $this->tasks->roleForId($context, $file['task_id']);
        if ($file === null || $role === null) {
            throw new ResourceNotFound;
        }
        $pins = $this->db->table('file_pins')->where('file_id', $fileId)->whereNull('deleted_at')->orderBy('number')->limit(500)->get();
        $comments = $pins->isEmpty() ? collect() : $this->db->table('comments')->whereIn('pin_id', $pins->pluck('id'))->whereNull('deleted_at')
            ->orderBy('created_at')->orderBy('id')->get(['id', 'pin_id', 'author_sub', 'body', 'created_at'])->groupBy(fn (object $c): string => trim((string) $c->pin_id));
        $people = $this->names->of(array_values(array_unique([...$pins->pluck('created_by')->all(), ...$comments->flatten(1)->pluck('author_sub')->all()])));
        $subtasks = $this->subtasks($context, $pins->pluck('subtask_id')->filter()->map(fn ($id): string => trim((string) $id))->all());

        return [
            'data' => $pins->map(function (object $p) use ($context, $role, $comments, $people, $subtasks): array {
                $id = trim((string) $p->id);
                $mine = $p->created_by === $context->sub;

                return [
                    'id' => $id, 'number' => (int) $p->number, 'x' => (float) $p->x, 'y' => (float) $p->y,
                    'resolved' => $p->resolved_at !== null,
                    // H66 (1): note / changes / question — resolved stays its own state.
                    'kind' => (string) $p->kind,
                    'created_by' => ['sub' => (string) $p->created_by, 'name' => $people[(string) $p->created_by] ?? ''],
                    'created_at' => (new \DateTimeImmutable((string) $p->created_at))->format(DATE_ATOM),
                    'subtask' => $p->subtask_id === null ? null : ($subtasks[trim((string) $p->subtask_id)] ?? ['id' => null, 'title' => null]),
                    'comments' => ($comments[$id] ?? collect())->map(fn (object $c): array => [
                        'id' => trim((string) $c->id),
                        'author' => ['sub' => (string) $c->author_sub, 'name' => $people[(string) $c->author_sub] ?? ''],
                        'body' => json_decode((string) $c->body, true),
                        'created_at' => (new \DateTimeImmutable((string) $c->created_at))->format(DATE_ATOM),
                    ])->values()->all(),
                    'can' => [
                        'reply' => $role->canComment(), 'resolve' => ProofPins::mayResolve($role, $mine),
                        'subtask' => $role->canEditTasks(), 'delete' => ProofPins::mayDelete($role, $mine),
                    ],
                ];
            })->values()->all(),
            'meta' => ['proofable' => $file['proofable'], 'can_pin' => $file['proofable'] && $role->canComment()],
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string|null, title: string|null}>
     */
    private function subtasks(WorkspaceContext $context, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $title = $this->db->table('tasks')->where('id', $id)->whereNull('deleted_at')->value('title');
            $out[$id] = is_string($title) && $this->tasks->roleForId($context, $id) !== null ? ['id' => $id, 'title' => $title] : ['id' => null, 'title' => null];
        }

        return $out;
    }
}
