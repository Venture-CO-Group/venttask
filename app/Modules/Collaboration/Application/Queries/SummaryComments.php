<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.12 (ADR-0025): the comments an AI summary may read — the last N live comments of ONE task, only
 * when this person can see the task (rule 2: otherwise 404, nothing read), exactly the comments its
 * timeline shows them. Per comment: the author's display name (never a sub, an e-mail address or a
 * photo), the time and the plain text (mentions as "@name", a task link as nothing, a link as its
 * words). Deleted comments are left out. Read in the workspace scope (RLS).
 */
final class SummaryComments
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly WorkspaceMembers $members,
    ) {}

    /** @return list<array{author: string, at: string, text: string}> oldest first */
    public function latest(WorkspaceContext $context, string $taskId, int $limit): array
    {
        if ($this->tasks->roleForId($context, $taskId) === null) {
            throw new ResourceNotFound;
        }
        $rows = $this->db->table('comments')->where('task_id', $taskId)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(max(0, $limit))
            ->get(['author_sub', 'imported_author', 'body_text', 'created_at']);
        $names = [];
        foreach ($this->members->handle($context) as $m) {
            $names[(string) $m['sub']] = (string) $m['name'];
        }
        $out = [];
        foreach ($rows->reverse() as $r) {
            $text = trim((string) $r->body_text);
            if ($text === '') {
                continue;
            }
            $out[] = [
                'author' => $names[(string) $r->author_sub] ?? (string) ($r->imported_author ?? ''),
                'at' => (new \DateTimeImmutable((string) $r->created_at))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i\Z'),
                'text' => $text,
            ];
        }

        return $out;
    }
}
