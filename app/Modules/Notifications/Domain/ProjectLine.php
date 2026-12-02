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
    /** H65 (3): an infected file on a post opens the post, too. */
    private const POSTS = ['project_post', 'post_reply', 'post_mentioned', 'post_file_infected'];

    /** M6.10 extra 4: a large project export is ready (or failed) — shown only while the project is. */
    public const EXPORTS = ['project_export_ready', 'project_export_failed'];

    /** M6.13 (H57 4): a mention in a project doc opens the page. M7.2: so does an infected file on it. */
    private const DOCS = ['doc_mentioned', 'doc_file_infected'];

    /** M7.8 (ADR-0022): an automation rule of the project paused itself — opens its automations. */
    public const AUTOMATIONS = ['automation_paused'];

    public static function is(string $kind): bool
    {
        return in_array($kind, self::AUTOMATIONS, true) || str_starts_with($kind, 'status_') || in_array($kind, self::POSTS, true) || in_array($kind, self::EXPORTS, true) || in_array($kind, self::DOCS, true);
    }

    /** @param  array<string, mixed>  $data  the line's data */
    public static function path(string $kind, string $slug, string $projectId, array $data): string
    {
        if (in_array($kind, self::AUTOMATIONS, true)) {
            return "/w/{$slug}/p/{$projectId}/automations";
        }
        if (in_array($kind, self::DOCS, true)) {
            $doc = is_string($data['doc_id'] ?? null) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $data['doc_id']) === 1 ? '?doc='.$data['doc_id'] : '';

            return "/w/{$slug}/p/{$projectId}/docs{$doc}";
        }
        if (in_array($kind, self::POSTS, true)) {
            $post = is_string($data['post_id'] ?? null) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $data['post_id']) === 1 ? '?post='.$data['post_id'] : '';

            return "/w/{$slug}/p/{$projectId}/messages{$post}";
        }

        return "/w/{$slug}/p/{$projectId}?status=1";
    }
}
