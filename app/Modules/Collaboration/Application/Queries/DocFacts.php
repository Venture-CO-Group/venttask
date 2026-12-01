<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.13 (H57 4): what a notification about a project doc needs (call inside the workspace's
 * scope) — its project, title and words. Null when the page is gone (deleted meanwhile).
 */
final class DocFacts
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{project_id: string, title: string, text: string}|null */
    public function of(string $docId): ?array
    {
        $doc = $this->db->table('project_docs')->where('id', $docId)->whereNull('deleted_at')->first(['project_id', 'title', 'body_text']);

        return $doc === null ? null : ['project_id' => (string) $doc->project_id, 'title' => (string) $doc->title, 'text' => (string) $doc->body_text];
    }
}
