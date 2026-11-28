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
        return array_map(fn (object $r): array => ['task_id' => trim((string) $r->task_id), 'text' => (string) $r->body_text, 'created_at' => (string) $r->created_at, 'edited' => $r->edited_at !== null],
            $this->db->select('select task_id, body_text, created_at, edited_at from comments where author_sub = ? and deleted_at is null order by created_at', [$sub]));
    }
}
