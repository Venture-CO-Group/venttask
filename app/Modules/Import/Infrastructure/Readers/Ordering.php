<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure\Readers;

use App\Modules\Import\Domain\Model\ImportedTask;

/** Parents before their subtasks, at any depth; source order otherwise. A parent cycle is broken. */
final class Ordering
{
    /**
     * @param  list<ImportedTask>  $tasks
     * @return list<ImportedTask>
     */
    public static function parentsFirst(array $tasks): array
    {
        $byId = [];
        foreach ($tasks as $task) {
            $byId[$task->externalId] ??= $task;
        }
        $done = [];
        $out = [];
        $visit = function (ImportedTask $task, array $path) use (&$visit, &$done, &$out, $byId): void {
            if (isset($done[$task->externalId])) {
                return;
            }
            $parent = $task->parentExternalId;
            if ($parent !== null && isset($byId[$parent]) && ! isset($path[$parent])) {
                $visit($byId[$parent], $path + [$task->externalId => true]);
            } elseif ($parent !== null && (! isset($byId[$parent]) || isset($path[$parent]))) {
                $task = new ImportedTask(...[...get_object_vars($task), 'parentExternalId' => null]); // its parent is not in this file, or a cycle
            }
            if (isset($done[$task->externalId])) {
                return;
            }
            $done[$task->externalId] = true;
            $out[] = $task;
        };
        foreach ($byId as $task) {
            $visit($task, []);
        }

        return $out;
    }
}
