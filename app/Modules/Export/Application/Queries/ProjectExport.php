<?php

declare(strict_types=1);

namespace App\Modules\Export\Application\Queries;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * spec 11.6: one project as data, in the shape of Asana's own exports — so the file is useful in a
 * spreadsheet, and the same file imported again (here or elsewhere) gives the same counts. Only
 * what the person sees; e-mail addresses only for owners and admins (the member list's rule).
 *
 * Reads the projects', tasks' and fields' tables directly (read-only, under RLS): the export is
 * the one place that needs all of them at once. Follow-up: behind each module's Queries.
 */
final class ProjectExport
{
    public const MAX_TASKS = 50_000;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly ProfileNames $names,
        private readonly AccountSettings $accounts,
    ) {}

    /**
     * M6.10 (Figma 156:26226): the Export dialog's options — completed tasks, subtasks as rows, comments.
     *
     * @return array{project: array{id: string, name: string}, tasks: list<array<string, mixed>>, fields: list<array<string, mixed>>}
     */
    public function read(WorkspaceContext $context, string $projectId, bool $withComments, bool $completed = true, bool $subtasks = true): array
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        $project = $this->db->table('projects')->where('id', $projectId)->first(['id', 'name']) ?? throw new ResourceNotFound;
        $top = $this->db->table('project_tasks as pt')->join('tasks as t', 't.id', '=', 'pt.task_id')->leftJoin('sections as s', 's.id', '=', 'pt.section_id')
            ->where('pt.project_id', $projectId)->whereNull('t.deleted_at')
            ->when(! $completed, fn ($q) => $q->whereNull('t.completed_at'))
            ->orderByRaw('s.position nulls first')->orderBy('pt.position')->limit(self::MAX_TASKS)
            ->get(['t.*', 's.name as section_name', 's.id as section_ref']);
        $tasks = $top->all();
        $parents = $top->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
        while ($subtasks && $parents !== [] && count($tasks) < self::MAX_TASKS) {
            $children = $this->db->table('tasks')->whereIn('parent_id', $parents)->whereNull('deleted_at')->when(! $completed, fn ($q) => $q->whereNull('completed_at'))->orderBy('position')->get();
            $tasks = [...$tasks, ...$children->all()];
            $parents = $children->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
        }
        $ids = array_map(fn (object $t): string => trim((string) $t->id), $tasks);

        // M7.2a (ADR-0027): every assignee in order; "assignee" stays the primary.
        $lists = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->db->table('task_assignees')->whereIn('task_id', $chunk)->orderBy('task_id')->orderBy('position')->get(['task_id', 'sub']) as $a) {
                $lists[trim((string) $a->task_id)][] = (string) $a->sub;
            }
        }
        $people = array_values(array_unique(array_filter([...array_map(fn (object $t): ?string => $t->assignee_sub, $tasks), ...array_merge([], ...array_values($lists))])));
        $names = $this->names->of($people);
        $emails = in_array($context->role, ['owner', 'admin'], true) ? array_map(fn (array $c): ?string => $c['email'], $this->accounts->contacts($people)) : [];
        $labels = $this->grouped($this->db->table('task_labels as tl')->join('labels as l', 'l.id', '=', 'tl.label_id')->whereIn('tl.task_id', $ids)->whereNull('l.deleted_at')->get(['tl.task_id', 'l.name']), 'name');
        $blockers = $this->grouped($this->db->table('task_dependencies')->whereIn('task_id', $ids)->get(['task_id', 'blocker_id']), 'blocker_id');
        $fields = $this->db->table('custom_fields')->where('project_id', $projectId)->whereNull('deleted_at')->orderBy('position')->get(['id', 'name', 'type'])->all();
        $values = $this->values($ids, array_map(fn (object $f): string => (string) $f->id, $fields));
        $comments = $withComments ? $this->comments($ids) : [];
        $byId = array_combine($ids, $tasks);

        return [
            'project' => ['id' => trim((string) $project->id), 'name' => (string) $project->name],
            'fields' => array_map(fn (object $f): array => ['id' => (string) $f->id, 'name' => (string) $f->name, 'type' => (string) $f->type], $fields),
            'tasks' => array_map(function (object $t) use ($names, $emails, $labels, $blockers, $values, $comments, $byId, $lists): array {
                $id = trim((string) $t->id);
                $parent = $t->parent_id === null ? null : trim((string) $t->parent_id);

                return [
                    'id' => $id,
                    'title' => (string) $t->title,
                    'notes' => (string) ($t->description_text ?? ''),
                    'section' => isset($t->section_name) ? (string) $t->section_name : null,
                    'parent_id' => $parent,
                    'parent_title' => $parent !== null && isset($byId[$parent]) ? (string) $byId[$parent]->title : null,
                    'assignee' => $t->assignee_sub === null ? null : ['sub' => (string) $t->assignee_sub, 'name' => $names[$t->assignee_sub] ?? '', 'email' => $emails[$t->assignee_sub] ?? null],
                    'assignees' => array_map(fn (string $sub): array => ['sub' => $sub, 'name' => $names[$sub] ?? '', 'email' => $emails[$sub] ?? null], $lists[$id] ?? []),
                    'start_on' => $t->start_on,
                    'due_on' => $t->due_on,
                    'due_at' => $t->due_at === null ? null : (new \DateTimeImmutable((string) $t->due_at))->format('Y-m-d\TH:i:s\Z'),
                    'completed_at' => $t->completed_at === null ? null : (new \DateTimeImmutable((string) $t->completed_at))->format('Y-m-d\TH:i:s\Z'),
                    'created_at' => (new \DateTimeImmutable((string) $t->created_at))->format('Y-m-d\TH:i:s\Z'),
                    'updated_at' => (new \DateTimeImmutable((string) $t->updated_at))->format('Y-m-d\TH:i:s\Z'),
                    'labels' => $labels[$id] ?? [],
                    'blocked_by' => array_map('trim', $blockers[$id] ?? []),
                    'values' => $values[$id] ?? [],
                    'comments' => $comments[$id] ?? [],
                ];
            }, $tasks),
        ];
    }

    /** How many live tasks (with subtasks) the project has — a large export goes to the background. */
    public function size(WorkspaceContext $context, string $projectId): int
    {
        if ($this->access->roleFor($context, $projectId) === null) {
            throw new ResourceNotFound;
        }
        $row = $this->db->selectOne(
            'with recursive tree as (
                select t.id from tasks t join project_tasks pt on pt.task_id = t.id where pt.project_id = ? and t.deleted_at is null
                union all
                select c.id from tasks c join tree on c.parent_id = tree.id where c.deleted_at is null
            ) select count(*) as n from tree',
            [$projectId],
        );

        return (int) ($row->n ?? 0);
    }

    /**
     * @param  iterable<object>  $rows
     * @return array<string, list<string>>
     */
    private function grouped(iterable $rows, string $column): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[trim((string) $row->task_id)][] = (string) $row->{$column};
        }

        return $out;
    }

    /**
     * Each value as text, option names joined — the way a spreadsheet shows it.
     *
     * @param  list<string>  $taskIds
     * @param  list<string>  $fieldIds
     * @return array<string, array<string, string>>
     */
    private function values(array $taskIds, array $fieldIds): array
    {
        if ($fieldIds === [] || $taskIds === []) {
            return [];
        }
        $rows = $this->db->table('task_field_values as v')->leftJoin('custom_field_options as o', 'o.id', '=', 'v.option_id')
            ->whereIn('v.task_id', $taskIds)->whereIn('v.field_id', $fieldIds)->get(['v.task_id', 'v.field_id', 'v.value_text', 'v.value_number', 'v.value_date', 'v.value_bool', 'v.value_sub', 'o.name as option']);
        $subs = $rows->pluck('value_sub')->filter()->unique()->map(fn ($s): string => (string) $s)->values()->all();
        $names = $this->names->of($subs);
        $out = [];
        foreach ($rows as $r) {
            $value = $r->option ?? $r->value_text ?? ($r->value_number !== null ? rtrim(rtrim((string) $r->value_number, '0'), '.') : null) ?? $r->value_date ?? ($r->value_bool ? 'true' : null) ?? ($r->value_sub !== null ? ($names[$r->value_sub] ?? '') : null);
            if ($value === null) {
                continue;
            }
            $key = trim((string) $r->task_id);
            $field = (string) $r->field_id;
            $out[$key][$field] = isset($out[$key][$field]) ? $out[$key][$field].', '.$value : (string) $value;
        }

        return $out;
    }

    /**
     * @param  list<string>  $taskIds
     * @return array<string, list<array{id: string, author: string, text: string, created_at: string}>>
     */
    private function comments(array $taskIds): array
    {
        $rows = $this->db->table('comments')->whereIn('task_id', $taskIds)->whereNull('deleted_at')->orderBy('created_at')->get(['id', 'task_id', 'author_sub', 'imported_author', 'body_text', 'created_at']);
        $names = $this->names->of($rows->pluck('author_sub')->unique()->map(fn ($s): string => (string) $s)->values()->all());
        $out = [];
        foreach ($rows as $c) {
            $out[trim((string) $c->task_id)][] = ['id' => (string) $c->id, 'author' => $names[(string) $c->author_sub] ?? (string) ($c->imported_author ?? ''), 'text' => (string) $c->body_text, 'created_at' => (new \DateTimeImmutable((string) $c->created_at))->format('Y-m-d\TH:i:s\Z')];
        }

        return $out;
    }
}
