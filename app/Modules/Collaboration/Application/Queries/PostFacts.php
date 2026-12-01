<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.6 E1: what a notification about a post needs (call inside the workspace's scope) — its
 * project, author, words (the reply's, when one is named) and who took part in its thread.
 */
final class PostFacts
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{project_id: string, author_sub: string, text: string, participants: list<string>}|null null: gone */
    public function of(string $postId, ?string $replyId = null): ?array
    {
        $post = $this->db->table('project_posts')->where('id', $postId)->whereNull('deleted_at')->first(['project_id', 'author_sub', 'body_text']);
        if ($post === null) {
            return null;
        }
        $text = (string) $post->body_text;
        if ($replyId !== null) {
            $reply = $this->db->table('comments')->where('id', $replyId)->where('post_id', $postId)->whereNull('deleted_at')->value('body_text');
            if (! is_string($reply)) {
                return null;
            }
            $text = $reply;
        }
        $participants = $this->db->table('comments')->where('post_id', $postId)->whereNull('deleted_at')->distinct()->pluck('author_sub')
            ->map(fn ($s): string => (string) $s)->values()->all();

        return ['project_id' => (string) $post->project_id, 'author_sub' => (string) $post->author_sub, 'text' => $text, 'participants' => $participants];
    }

    /**
     * The project a post belongs to — also once it was deleted (M6.11 review S2: an infected file's
     * verdict may arrive after its post went to the bin). Null only when there is no such row.
     */
    public function projectOf(string $postId): ?string
    {
        $project = $this->db->table('project_posts')->where('id', $postId)->value('project_id');

        return $project === null ? null : trim((string) $project);
    }

    /** M6.10: takes the post row's lock for the rest of the transaction (its files' count, Files). */
    public function lock(string $postId): void
    {
        $this->db->table('project_posts')->where('id', $postId)->lockForUpdate()->value('id');
    }
}
