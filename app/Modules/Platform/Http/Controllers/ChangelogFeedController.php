<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * GET /changelog.json — ventTask's public release notes, read hourly by ventHub
 * (ventHub docs/integrations/changelog-feed.md): {entries: [{id, version?, title, body?, kind,
 * published_at, url?}]}, newest first. Public product content kept in resources/data/changelog.json
 * (validated by tests/Feature/Platform/ChangelogFeedTest.php). The route runs outside the web
 * middleware: no session, no cookie, nothing personal — the same answer for everyone, cacheable.
 */
final class ChangelogFeedController
{
    public function __invoke(): JsonResponse
    {
        /** @var array{entries: list<array<string, string>>} $feed */
        $feed = json_decode((string) file_get_contents(resource_path('data/changelog.json')), true, 8, JSON_THROW_ON_ERROR);

        return response()->json(['entries' => $feed['entries']], 200, [
            'Cache-Control' => 'public, max-age=3600',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
