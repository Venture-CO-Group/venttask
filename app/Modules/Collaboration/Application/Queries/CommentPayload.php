<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.7 (ADR-0021): a comment as an outgoing webhook carries it — its id, the task, the author, the
 * allowlisted Tiptap body (never HTML) — only when $context (the endpoint's creator, right now) can
 * see the task it is on (rule 2). Null for a deleted comment. Call inside the workspace's scope.
 */
final class CommentPayload
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly ProfileNames $names,
    ) {}

    /** @return array<string, mixed>|null */
    public function of(WorkspaceContext $context, string $taskId, string $commentId): ?array
    {
        $comment = $this->db->table('comments')->where('id', $commentId)->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('task_id', $taskId)->orWhereNotNull('pin_id')) // on that task (or a pin on its file)
            ->first(['id', 'author_sub', 'body', 'version', 'created_at']);
        if ($comment === null || $this->tasks->roleForId($context, $taskId) === null) {
            return null;
        }
        $author = (string) $comment->author_sub;

        return [
            'id' => (string) $comment->id,
            'task_id' => $taskId,
            'author' => ['sub' => $author, 'name' => $this->names->of([$author])[$author] ?? ''],
            'body' => json_decode((string) $comment->body, true),
            'version' => (int) $comment->version,
            'created_at' => CarbonImmutable::parse((string) $comment->created_at)->utc()->toIso8601ZuluString(),
        ];
    }
}
