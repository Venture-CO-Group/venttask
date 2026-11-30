<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/** Comments the person wrote (as plain text), for the personal data export. */
final class CommentData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'comments';
    }

    public function for(string $sub): array
    {
        // M6.6: a reply to a project post names its post instead of a task; the person's posts follow.
        $comments = array_map(fn (object $r): array => array_filter(['task_id' => $r->task_id === null ? null : trim((string) $r->task_id), 'post_id' => $r->post_id === null ? null : trim((string) $r->post_id), 'pin_id' => $r->pin_id === null ? null : trim((string) $r->pin_id), 'text' => (string) $r->body_text, 'created_at' => (string) $r->created_at, 'edited' => $r->edited_at !== null], fn ($v): bool => $v !== null),
            $this->db->select('select task_id, post_id, pin_id, body_text, created_at, edited_at from comments where author_sub = ? and deleted_at is null order by created_at', [$sub]));
        $posts = array_map(fn (object $r): array => ['post_id' => trim((string) $r->id), 'project_id' => trim((string) $r->project_id), 'text' => (string) $r->body_text, 'created_at' => (string) $r->created_at, 'edited' => $r->edited_at !== null],
            $this->db->select('select id, project_id, body_text, created_at, edited_at from project_posts where author_sub = ? and deleted_at is null order by created_at', [$sub]));

        return [...$comments, ...$posts];
    }
}
