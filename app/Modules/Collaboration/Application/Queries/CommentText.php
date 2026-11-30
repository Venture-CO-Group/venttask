<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Files\Application\Queries\TaskFiles;
use Illuminate\Database\ConnectionInterface;

/** The plain text of a live comment (an excerpt for a notification) — inside the workspace scope. */
final class CommentText
{
    public function __construct(private readonly ConnectionInterface $db, private readonly TaskFiles $files) {}

    public function of(string $commentId): ?string
    {
        $text = $this->db->table('comments')->where('id', $commentId)->whereNull('deleted_at')->value('body_text');

        return is_string($text) ? $text : null;
    }

    /**
     * M6.6 E4: the proofing pin a comment belongs to — its image's name and the pin's number — so a
     * notification can say "on hero-v3.png #2". Null for a comment on a task or a post.
     *
     * @return array{file: string, number: int}|null
     */
    public function pinOf(string $commentId): ?array
    {
        $pin = $this->db->table('comments as c')->join('file_pins as p', 'p.id', '=', 'c.pin_id')->where('c.id', $commentId)->first(['p.file_id', 'p.number']);
        $file = $pin === null ? null : $this->files->image(trim((string) $pin->file_id));

        return $file === null ? null : ['file' => $file['name'], 'number' => (int) $pin->number];
    }
}
