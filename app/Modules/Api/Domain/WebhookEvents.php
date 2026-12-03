<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

/**
 * ADR-0021 / spec 17: the event catalogue an endpoint subscribes to, and which domain change becomes
 * which webhook event. Only additions — a type a receiver already handles never changes meaning.
 */
final class WebhookEvents
{
    public const TYPES = [
        'task.created', 'task.updated', 'task.completed', 'task.deleted',
        'comment.created',
        'project.created', 'project.updated',
        'member.joined',
    ];

    /** The test ping (never subscribed to; sent on request only). */
    public const PING = 'ping';

    /** The editor's groups (Figma 174:27529). */
    public const GROUPS = [
        'tasks' => ['task.created', 'task.updated', 'task.completed', 'task.deleted'],
        'comments' => ['comment.created'],
        'projects' => ['project.created', 'project.updated', 'member.joined'],
    ];

    /** Task changes that are an update to the task itself (a move, a project added, an approval…). */
    private const TASK_UPDATES = ['updated', 'moved', 'project_added', 'project_removed', 'restored', 'converted', 'approval', 'approval_asked', 'approval_undone', 'follow_up_of'];

    /**
     * The webhook event for a TaskChanged, or null when none: completing is task.completed (reopening an
     * ordinary update), deleting task.deleted.
     *
     * @param  array<string, mixed>  $values
     */
    public static function forTask(string $kind, array $values): ?string
    {
        return match (true) {
            in_array($kind, ['created', 'follow_up_created'], true) => 'task.created',
            $kind === 'deleted' => 'task.deleted',
            $kind === 'updated' && ($values['completed'] ?? null) === true => 'task.completed',
            in_array($kind, self::TASK_UPDATES, true) => 'task.updated',
            default => null,
        };
    }

    public static function forComment(string $kind): ?string
    {
        return $kind === 'posted' ? 'comment.created' : null;
    }

    public static function forProject(string $kind): ?string
    {
        return match ($kind) {
            'created' => 'project.created',
            'updated', 'status', 'restored' => 'project.updated',
            default => null,
        };
    }

    /**
     * @param  list<mixed>  $events
     * @return list<string> the known types among them, in catalogue order
     */
    public static function clean(array $events): array
    {
        return array_values(array_intersect(self::TYPES, array_map('strval', $events)));
    }
}
