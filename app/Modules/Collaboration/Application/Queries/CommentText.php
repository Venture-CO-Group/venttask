<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/** The plain text of a live comment (an excerpt for a notification) — inside the workspace scope. */
final class CommentText
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function of(string $commentId): ?string
    {
        $text = $this->db->table('comments')->where('id', $commentId)->whereNull('deleted_at')->value('body_text');

        return is_string($text) ? $text : null;
    }
}
