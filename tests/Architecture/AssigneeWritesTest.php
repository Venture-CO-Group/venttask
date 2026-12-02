<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * ADR-0027: one write path for a task's assignees. `tasks.assignee_sub` (the primary) and the
 * `task_assignees` rows change only in TaskAssignees; a writer that inserts new tasks with a plain
 * insert hands their lists to TaskAssignees::seed in the same change.
 */

const ASSIGNEE_WRITER = 'app/Modules/Tasks/Application/Actions/TaskAssignees.php';

/** @return array<string, string> relative path → source, for every PHP file under app/ outside migrations */
function assigneeSources(): array
{
    $out = [];
    foreach ((new Finder)->files()->in(dirname(__DIR__, 2).'/app')->name('*.php')->notPath('Database/Migrations') as $file) {
        $out['app/'.str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
    }

    return $out;
}

it('writes task_assignees only in TaskAssignees', function () {
    $offenders = [];
    foreach (assigneeSources() as $path => $source) {
        if ($path !== ASSIGNEE_WRITER && preg_match("/table\\(\\s*'task_assignees'\\s*\\)(?:(?!;).)*->(insert|update|delete|upsert|insertOrIgnore)\\s*\\(/s", $source) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('changes tasks.assignee_sub of an existing task only in TaskAssignees', function () {
    $offenders = [];
    foreach (assigneeSources() as $path => $source) {
        if ($path === ASSIGNEE_WRITER) {
            continue;
        }
        // `$task->assignee_sub = …` or an update() whose array names assignee_sub (a form's own
        // assignee_sub is another table's column: forms are allowed).
        $assigns = preg_match('/->assignee_sub\s*=(?![=>])/', $source) === 1;
        $updates = preg_match_all("/->update\\(\\s*\\[[^;]*?'assignee_sub'\\s*=>/s", $source, $m, PREG_OFFSET_CAPTURE) > 0
            && collect($m[0])->contains(fn (array $hit): bool => ! str_contains(substr($source, max(0, $hit[1] - 200), 200), "table('forms')"));
        if ($assigns || $updates) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('hands the lists of tasks inserted with an assignee to TaskAssignees', function () {
    $offenders = [];
    foreach (assigneeSources() as $path => $source) {
        $inserts = preg_match("/Task::query\\(\\)->create\\(|table\\(\\s*'tasks'\\s*\\)->insert\\(/", $source) === 1;
        if ($inserts && str_contains($source, "'assignee_sub'") && ! str_contains($source, 'assignees->seed(')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});
