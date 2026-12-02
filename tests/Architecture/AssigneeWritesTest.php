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

/** Does this source write task_assignees rows? (query builder in either quote style, or raw SQL) */
function writesAssigneeRows(string $source): bool
{
    return preg_match("/table\\(\\s*['\"]task_assignees['\"]\\s*\\)(?:(?!;).)*->(insert|update|delete|upsert|insertOrIgnore|updateOrInsert)\\s*\\(/s", $source) === 1
        || preg_match('/(insert\s+into|update|delete\s+from)\s+"?task_assignees\b/i', $source) === 1;
}

/** Does this source change an existing task's assignee_sub? (forms have their own assignee_sub: allowed) */
function writesPrimary(string $source): bool
{
    if (preg_match('/->assignee_sub\s*=(?![=>])/', $source) === 1
        || preg_match("/(forceFill|setAttribute)\\(\\s*(\\[\\s*)?['\"]assignee_sub['\"]/", $source) === 1
        || preg_match('/update\s+"?tasks"?\s+set\s+[^;]*assignee_sub/i', $source) === 1) {
        return true;
    }
    if (preg_match_all("/->update\\(\\s*\\[[^;]*?['\"]assignee_sub['\"]\\s*=>/s", $source, $m, PREG_OFFSET_CAPTURE) > 0) {
        foreach ($m[0] as $hit) {
            if (! str_contains(substr($source, max(0, $hit[1] - 200), 200), "table('forms')")) {
                return true;
            }
        }
    }

    return false;
}

it('recognises the writes it forbids (the patterns themselves are tested)', function () {
    expect(writesAssigneeRows("\$db->table('task_assignees')->where('task_id', \$id)->delete();"))->toBeTrue()
        ->and(writesAssigneeRows('$db->table("task_assignees")->insert($rows);'))->toBeTrue()
        ->and(writesAssigneeRows("\$db->statement('insert into task_assignees (sub) values (?)', [\$s]);"))->toBeTrue()
        ->and(writesAssigneeRows("\$db->table('task_assignees')->where('task_id', \$id)->pluck('sub');"))->toBeFalse()
        ->and(writesPrimary('$task->assignee_sub = $sub;'))->toBeTrue()
        ->and(writesPrimary("\$task->forceFill(['assignee_sub' => \$sub]);"))->toBeTrue()
        ->and(writesPrimary("\$task->setAttribute('assignee_sub', \$sub);"))->toBeTrue()
        ->and(writesPrimary("\$db->statement('update tasks set assignee_sub = ? where id = ?', [\$s, \$id]);"))->toBeTrue()
        ->and(writesPrimary("\$db->table('tasks')->where('id', \$id)->update(['assignee_sub' => null]);"))->toBeTrue()
        ->and(writesPrimary("\$this->db->table('forms')->where('id', \$f)->update(['assignee_sub' => null]);"))->toBeFalse()
        ->and(writesPrimary('if ($task->assignee_sub === $sub) {}'))->toBeFalse();
});

it('writes task_assignees only in TaskAssignees', function () {
    $offenders = [];
    foreach (assigneeSources() as $path => $source) {
        if ($path !== ASSIGNEE_WRITER && writesAssigneeRows($source)) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('changes tasks.assignee_sub of an existing task only in TaskAssignees', function () {
    $offenders = [];
    foreach (assigneeSources() as $path => $source) {
        if ($path !== ASSIGNEE_WRITER && writesPrimary($source)) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('hands the lists of tasks inserted with an assignee to TaskAssignees in the same method', function () {
    $offenders = [];
    foreach (assigneeSources() as $path => $source) {
        // Each method that inserts a task row carrying assignee_sub — or whose class builds those rows — seeds the lists.
        if (preg_match("/Task::query\\(\\)->create\\(|table\\(\\s*['\"]tasks['\"]\\s*\\)->insert\\(/", $source) !== 1 || ! str_contains($source, "'assignee_sub'")) {
            continue;
        }
        foreach (preg_split('/\n    (?:public|private|protected) function /', $source) ?: [] as $method) {
            $inserts = preg_match("/Task::query\\(\\)->create\\(|table\\(\\s*['\"]tasks['\"]\\s*\\)->insert\\(/", $method) === 1;
            if ($inserts && ! str_contains($method, 'assignees->seed(') && ! str_contains($method, 'assignees->put(')) {
                $offenders[] = $path;
                break;
            }
        }
    }

    expect($offenders)->toBe([]);
});
