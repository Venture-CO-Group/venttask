<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Infrastructure;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Collaboration\Domain\Contracts\CommentCopies;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/** The Collaboration side of a duplicated project: the comments go along, already allowlisted JSON. */
final class DatabaseCommentCopies implements CommentCopies
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
    ) {}

    public function copy(WorkspaceContext $context, array $taskMap): int
    {
        $count = 0;
        foreach (array_chunk(array_keys($taskMap), 500) as $chunk) {
            $rows = $this->db->table('comments')->whereIn('task_id', $chunk)->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')
                ->get(['task_id', 'author_sub', 'imported_author', 'body', 'body_text', 'created_at']);
            $names = $this->names->of($rows->pluck('author_sub')->filter(fn ($s) => is_string($s) && ! str_starts_with($s, 'external:'))->unique()->values()->all());
            $insert = [];
            foreach ($rows as $c) {
                $to = $taskMap[trim((string) $c->task_id)] ?? null;
                if ($to === null) {
                    continue;
                }
                $insert[] = [
                    'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'task_id' => $to,
                    'author_sub' => (string) $c->author_sub, 'imported_from' => 'duplicate',
                    'imported_author' => mb_substr((string) ($c->imported_author ?? $names[(string) $c->author_sub] ?? ''), 0, 255),
                    'body' => $c->body, 'body_text' => $c->body_text, 'version' => 1, 'created_at' => $c->created_at, 'updated_at' => now(),
                ];
            }
            foreach (array_chunk($insert, 300) as $part) {
                $this->db->table('comments')->insert($part);
            }
            $count += count($insert);
        }

        return $count;
    }
}
