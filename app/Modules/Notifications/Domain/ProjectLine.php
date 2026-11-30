<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Domain;

/**
 * Notification lines about a project rather than a task: status updates (M6.3 N6) and project
 * messages (M6.6 E1). They carry the project in their data, show only while the reader may still
 * see it (rule 2) and open the project's page.
 */
final class ProjectLine
{
    private const POSTS = ['project_post', 'post_reply', 'post_mentioned'];

    public static function is(string $kind): bool
    {
        return str_starts_with($kind, 'status_') || in_array($kind, self::POSTS, true);
    }

    /** @param  array<string, mixed>  $data  the line's data */
    public static function path(string $kind, string $slug, string $projectId, array $data): string
    {
        if (in_array($kind, self::POSTS, true)) {
            $post = is_string($data['post_id'] ?? null) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $data['post_id']) === 1 ? '?post='.$data['post_id'] : '';

            return "/w/{$slug}/p/{$projectId}/messages{$post}";
        }

        return "/w/{$slug}/p/{$projectId}?status=1";
    }
}
