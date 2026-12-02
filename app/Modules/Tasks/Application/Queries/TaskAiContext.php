<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Collaboration\Application\Queries\SummaryComments;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Domain\Models\Task;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.12 (ADR-0025): the only data a breakdown or a summary sends to the model — about ONE task the
 * person can see (the caller has checked: rule 2), minimised:
 *
 *  - breakdown: the task's title and description (plain text), the titles of its live subtasks, the
 *    members of its project by name and sub (only they may be proposed as assignees), today, the time
 *    zone, the language;
 *  - summary: the title, the description and the last 50 comments this person can see (author's
 *    display name, time, plain text), today, the time zone, the language.
 *
 * Never: another task, another workspace's row (RLS), a file, a secret, an e-mail address — a member's
 * address is never read, and an address someone typed into the text is replaced by "[email]".
 */
final class TaskAiContext
{
    public const MAX_COMMENTS = 50;

    private const MAX_DESCRIPTION = 8000;

    private const MAX_COMMENT = 2000;

    private const MAX_SUBTASKS = 100;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly WorkspaceMembers $members,
        private readonly SummaryComments $comments,
        private readonly UserClock $clock,
    ) {}

    /** @return array<string, mixed> */
    public function breakdown(WorkspaceContext $context, Task $task, string $language): array
    {
        $subtasks = $this->db->table('tasks')->where('parent_id', $task->id)->whereNull('deleted_at')
            ->orderBy('created_at')->orderBy('id')->limit(self::MAX_SUBTASKS)->pluck('title')
            ->map(fn ($t): string => self::clean((string) $t, 500))->values()->all();

        return [
            ...$this->clockData($context, $language),
            'task' => ['title' => self::clean($task->title, 500), 'description' => self::clean((string) $task->description_text, self::MAX_DESCRIPTION)],
            'existing_subtasks' => $subtasks,
            'members' => $this->assignable($context, $task),
        ];
    }

    /** @return array<string, mixed> */
    public function summary(WorkspaceContext $context, Task $task, string $language): array
    {
        return [
            ...$this->clockData($context, $language),
            'task' => ['title' => self::clean($task->title, 500), 'description' => self::clean((string) $task->description_text, self::MAX_DESCRIPTION)],
            'comments' => array_map(
                fn (array $c): array => ['author' => self::clean($c['author'], 120), 'at' => $c['at'], 'text' => self::clean($c['text'], self::MAX_COMMENT)],
                $this->comments->latest($context, $task->id, self::MAX_COMMENTS),
            ),
        ];
    }

    /**
     * Who a breakdown may propose as an assignee (ADR-0027: a member of the task's project): the
     * members of the first of the task's projects this person can see, by name and sub. A task in no
     * project (a personal one): only the person themselves.
     *
     * @return list<array{sub: string, name: string}>
     */
    public function assignable(WorkspaceContext $context, Task $task): array
    {
        $names = [];
        foreach ($this->members->handle($context) as $m) {
            if ($m['name'] !== '') {
                $names[(string) $m['sub']] = (string) $m['name'];
            }
        }
        $project = null;
        foreach ($this->db->table('project_tasks')->where('task_id', $task->root_id)->orderBy('project_id')->pluck('project_id') as $id) {
            if ($this->projects->roleFor($context, trim((string) $id)) !== null) {
                $project = trim((string) $id);
                break;
            }
        }
        $subs = $project === null
            ? [(string) $context->sub]
            : $this->db->table('project_members')->where('project_id', $project)->orderBy('sub')->pluck('sub')->map(fn ($s): string => (string) $s)->all();

        $out = [];
        foreach ($subs as $sub) {
            if (isset($names[$sub])) {
                $out[] = ['sub' => $sub, 'name' => self::clean($names[$sub], 120)];
            }
        }

        return $out;
    }

    /** @return array{today: string, weekday: string, timezone: string, language: string} */
    private function clockData(WorkspaceContext $context, string $language): array
    {
        $today = $this->clock->today($context->sub);

        return ['today' => $today->format('Y-m-d'), 'weekday' => $today->format('l'), 'timezone' => $this->clock->timeZone($context->sub)->getName(), 'language' => $language];
    }

    /** Plain text, at most $max characters, with every e-mail address someone typed replaced. */
    public static function clean(string $text, int $max): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        // Any recognisable address: Unicode local parts and domains (IDN), and the full-width / small
        // "@" look-alikes (security review S1). A deliberately spelled-out one ("name at domain") stays.
        $text = preg_replace('/[\p{L}\p{N}._%+\-]+[@\x{FF20}\x{FE6B}][\p{L}\p{N}\-]+(?:[.\x{FF0E}\x{3002}][\p{L}\p{N}\-]+)+/u', '[email]', $text) ?? '';

        return mb_substr(trim($text), 0, $max);
    }
}
