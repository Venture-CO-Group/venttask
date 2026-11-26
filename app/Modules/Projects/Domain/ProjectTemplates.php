<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

/**
 * Project templates as data (spec 7.1): their sections and sample tasks are message keys
 * (lang/{locale}/app.json → templates.*), written in the creator's language. A section marked
 * done is the board's "done column" (spec 4).
 */
final class ProjectTemplates
{
    /** @var array<string, list<array{key: string, done?: bool, tasks?: list<string>}>> */
    private const TEMPLATES = [
        'blank' => [],
        'kanban' => [
            ['key' => 'todo', 'tasks' => ['kanban1', 'kanban2']],
            ['key' => 'doing'],
            ['key' => 'done', 'done' => true],
        ],
        'weekly' => [
            ['key' => 'mon', 'tasks' => ['weekly1']],
            ['key' => 'tue'],
            ['key' => 'wed'],
            ['key' => 'thu'],
            ['key' => 'fri', 'tasks' => ['weekly2']],
        ],
        'client' => [
            ['key' => 'incoming', 'tasks' => ['client1']],
            ['key' => 'planning'],
            ['key' => 'production'],
            ['key' => 'approval', 'tasks' => ['client2']],
            ['key' => 'done', 'done' => true],
        ],
        'grant' => [
            ['key' => 'prep', 'tasks' => ['grant1', 'grant2']],
            ['key' => 'submission'],
            ['key' => 'implementation'],
            ['key' => 'settlement'],
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TEMPLATES);
    }

    public static function exists(string $key): bool
    {
        return isset(self::TEMPLATES[$key]);
    }

    /**
     * @return list<array{name: string, done: bool, tasks: list<string>}> message keys
     */
    public static function sections(string $key): array
    {
        return array_map(fn (array $section): array => [
            'name' => "templates.section.{$section['key']}",
            'done' => $section['done'] ?? false,
            'tasks' => array_map(fn (string $task): string => "templates.task.{$task}", $section['tasks'] ?? []),
        ], self::TEMPLATES[$key] ?? []);
    }
}
