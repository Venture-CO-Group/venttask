<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Http\Resources;

/**
 * M7.9 (ADR-0023): the public board's own shape — never the /v1 task resource, so a field added to
 * the API later cannot slip onto a public page. Every key is named here; anything else the query
 * might carry is dropped.
 */
final class PublicBoardResource
{
    /**
     * @param  array{project: string, workspace: string, updated_at: string, sections: list<array{name: string|null, done: bool, tasks: list<array{title: string, done: bool, due: array{date: string, timed: bool}|null, labels: list<array{name: string, color: string}>, assignees: list<string>, more: int}>}>}  $board
     * @return array{project: string, workspace: string, updated_at: string, sections: list<array{name: string|null, done: bool, count: int, tasks: list<array{title: string, done: bool, due: array{date: string, timed: bool}|null, labels: list<array{name: string, color: string}>, assignees: list<string>, more: int}>}>}
     */
    public static function make(array $board): array
    {
        return [
            'project' => $board['project'],
            'workspace' => $board['workspace'],
            'updated_at' => $board['updated_at'],
            'sections' => array_map(fn (array $s): array => [
                'name' => $s['name'],
                'done' => $s['done'],
                'count' => count($s['tasks']),
                'tasks' => array_map(fn (array $t): array => [
                    'title' => $t['title'],
                    'done' => $t['done'],
                    'due' => $t['due'] === null ? null : ['date' => $t['due']['date'], 'timed' => $t['due']['timed']],
                    'labels' => array_map(fn (array $l): array => ['name' => $l['name'], 'color' => $l['color']], $t['labels']),
                    'assignees' => array_values($t['assignees']),
                    'more' => $t['more'],
                ], $s['tasks']),
            ], $board['sections']),
        ];
    }
}
