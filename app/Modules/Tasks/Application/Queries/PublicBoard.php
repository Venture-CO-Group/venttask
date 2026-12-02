<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Fields\Application\Queries\Labels;
use App\Modules\Fields\Application\Queries\TaskExtras;
use App\Modules\Projects\Application\Queries\ProjectNames;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Domain\BoardLinkRefused;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M7.9 (ADR-0023; Figma 167:26634 dev notes 4–5): a public board found by its link's token — outside
 * every workspace. The owner-role function venttask_board_for_token() answers for the exact hash
 * only, and only while the link may be shown (live; project neither private, archived nor trashed;
 * workspace not deleted, its switch on). Everything else is read inside that one workspace's scope as
 * the link's own system actor, narrowed to that one project.
 *
 * The projection is an allowlist: section names and order; per top-level task its title and done
 * state, and — as the link's options say — its due date, its labels (name and colour token) and its
 * assignees' initials (at most three, then a count). Never: a description, a comment, a file, a custom
 * field, a name, an e-mail address, a sub, an internal id (not even the task's), a subtask or a task
 * of another project. An unknown, malformed, replaced or revoked token is the same 404, whatever the
 * reason — and the lookup runs the same single query for each.
 */
final class PublicBoard
{
    /** A board this size is plenty for a shared overview; the rest is not shown (no paging on a public page). */
    public const MAX_TASKS = 1000;

    public const ACTOR_PREFIX = 'system:board:';

    private const HUES = ['task', 'mail', 'studio', 'pay', 'support', 'sso', 'vault', 'sec'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly ProjectNames $projects,
        private readonly ProjectSections $sections,
        private readonly TaskExtras $extras,
        private readonly Labels $labels,
        private readonly ProfileNames $names,
    ) {}

    /** @return array{link_id: string, workspace_id: string, project_id: string, options: array{show_assignees: bool, show_due: bool, show_labels: bool}} */
    public function resolve(string $token): array
    {
        // Every token is looked up the same way (a malformed one hashes to nothing that exists): one query, one answer.
        $shaped = preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
        $row = $this->db->selectOne('select link_id, workspace_id, project_id, options from venttask_board_for_token(?)', [hash('sha256', $shaped ? $token : "invalid:{$token}")]);
        if ($row === null || ! $shaped) {
            throw BoardLinkRefused::notFound();
        }

        return [
            'link_id' => trim((string) $row->link_id), 'workspace_id' => trim((string) $row->workspace_id), 'project_id' => trim((string) $row->project_id),
            'options' => PublicBoardLinks::options((string) $row->options),
        ];
    }

    /**
     * @param  array{link_id: string, workspace_id: string, project_id: string, options: array{show_assignees: bool, show_due: bool, show_labels: bool}}  $found
     * @return array{project: string, workspace: string, updated_at: string, sections: list<array{name: string|null, done: bool, tasks: list<array{title: string, done: bool, due: array{date: string, timed: bool}|null, labels: list<array{name: string, color: string}>, assignees: list<string>, more: int}>}>}
     */
    public function board(array $found): array
    {
        $context = WorkspaceContext::scoped(self::ACTOR_PREFIX.$found['link_id'], $found['workspace_id'], 'owner');

        return $this->scope->run($context, function () use ($context, $found): array {
            $projectId = $found['project_id'];
            $options = $found['options'];
            $name = $this->projects->shareable([$projectId])[$projectId] ?? throw BoardLinkRefused::notFound();
            $workspace = (string) $this->db->table('workspaces')->where('id', $found['workspace_id'])->value('name');

            $rows = $this->db->table('project_tasks as pt')->join('tasks as t', 't.id', '=', 'pt.task_id')
                ->where('pt.project_id', $projectId)->whereNull('t.deleted_at')->whereNull('t.parent_id')
                ->orderBy('pt.position')->orderBy('pt.task_id')->limit(self::MAX_TASKS)
                ->get(['t.id', 't.title', 't.completed_at', 't.due_on', 't.due_at', 't.updated_at', 'pt.section_id'])->all();
            $ids = array_map(fn (object $r): string => trim((string) $r->id), $rows);

            $labelsOf = [];
            if ($options['show_labels'] && $ids !== []) {
                $byId = [];
                foreach ($this->labels->for($context) as $label) {
                    $byId[$label['id']] = ['name' => $label['name'], 'color' => in_array($label['color'], self::HUES, true) ? $label['color'] : 'task'];
                }
                foreach ($this->extras->forProject($context, $projectId)['labels'] as $taskId => $labelIds) {
                    $labelsOf[(string) $taskId] = array_values(array_filter(array_map(fn (string $l): ?array => $byId[$l] ?? null, $labelIds)));
                }
            }

            $assigneesOf = [];
            $initials = [];
            if ($options['show_assignees'] && $ids !== []) {
                foreach ($this->db->table('task_assignees')->whereIn('task_id', $ids)->orderBy('task_id')->orderBy('position')->get(['task_id', 'sub']) as $a) {
                    $assigneesOf[trim((string) $a->task_id)][] = (string) $a->sub;
                }
                foreach ($this->names->of(array_values(array_unique(array_merge([], ...array_values($assigneesOf))))) as $sub => $person) {
                    $initials[$sub] = self::initials($person);
                }
            }

            $updated = (string) ($this->db->table('projects')->where('id', $projectId)->value('updated_at') ?? now());
            $columns = [];
            foreach ($this->sections->ofProject($projectId) as $section) {
                $columns[(string) $section['id']] = ['name' => (string) $section['name'], 'done' => (bool) $section['is_done_column'], 'tasks' => []];
            }
            foreach ($rows as $row) {
                $id = trim((string) $row->id);
                if ((string) $row->updated_at > $updated) {
                    $updated = (string) $row->updated_at;
                }
                $section = $row->section_id !== null && isset($columns[trim((string) $row->section_id)]) ? trim((string) $row->section_id) : '';
                $columns[$section] ??= ['name' => null, 'done' => false, 'tasks' => []];
                $people = array_values(array_filter(array_map(fn (string $s): string => $initials[$s] ?? '', $assigneesOf[$id] ?? [])));
                $columns[$section]['tasks'][] = [
                    'title' => (string) $row->title,
                    'done' => $row->completed_at !== null,
                    'due' => ! $options['show_due'] ? null : ($row->due_on !== null
                        ? ['date' => substr((string) $row->due_on, 0, 10), 'timed' => false]
                        : ($row->due_at !== null ? ['date' => (new \DateTimeImmutable((string) $row->due_at))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM), 'timed' => true] : null)),
                    'labels' => $labelsOf[$id] ?? [],
                    'assignees' => array_slice($people, 0, 3),
                    'more' => max(0, count($people) - 3),
                ];
            }
            // Tasks without a section come first (as on the board), only when there are any.
            if (isset($columns[''])) {
                $columns = ['' => $columns['']] + $columns;
            }

            return [
                'project' => $name,
                'workspace' => $workspace,
                'updated_at' => (new \DateTimeImmutable($updated))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
                'sections' => array_values($columns),
            ];
        });
    }

    /** "Anna Kovács" → "AK"; one word → its first letter. Letters only — never the name itself. */
    public static function initials(string $name): string
    {
        $words = preg_split('/[\s\-]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '';
        }
        $first = mb_substr($words[0], 0, 1);
        $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
