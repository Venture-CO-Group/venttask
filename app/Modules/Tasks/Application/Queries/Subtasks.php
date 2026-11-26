<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Validation\ValidationException;

/** A task's subtasks in order, keyset-paginated by (position, id). */
final class Subtasks
{
    public function __construct(private readonly TaskAccess $access) {}

    /** @return array{tasks: list<Task>, next_cursor: string|null} */
    public function handle(WorkspaceContext $context, string $parentId, ?string $cursor = null, int $perPage = 500): array
    {
        $parent = Task::query()->find($parentId);
        if ($parent === null || $this->access->roleFor($context, $parent) === null) {
            throw new ResourceNotFound;
        }

        $query = Task::query()->where('parent_id', $parent->id)->orderBy('position')->orderBy('id')->limit($perPage + 1);
        if ($cursor !== null) {
            $after = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
            if (! is_array($after) || ! is_string($after[0] ?? null) || ! is_string($after[1] ?? null)) {
                throw ValidationException::withMessages(['cursor' => 'Invalid cursor.']);
            }
            $query->whereRaw('(position, id) > (?, ?)', [$after[0], $after[1]]);
        }

        $tasks = $query->get()->all();
        $next = null;
        if (count($tasks) > $perPage) {
            array_pop($tasks);
            $last = end($tasks);
            $next = rtrim(strtr(base64_encode(json_encode([$last->position, $last->id], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        }

        return ['tasks' => $tasks, 'next_cursor' => $next];
    }
}
