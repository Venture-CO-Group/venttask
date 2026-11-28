<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Infrastructure;

use App\Modules\Collaboration\Domain\Contracts\CommentImports;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

final class DatabaseCommentImports implements CommentImports
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function add(WorkspaceContext $context, string $taskId, ?string $authorSub, string $authorName, string $text, ?string $createdAt, string $source): ?string
    {
        $lines = array_values(array_filter(array_map('rtrim', preg_split('/\R/u', mb_substr($text, 0, 20000)) ?: []), fn (string $l): bool => trim($l) !== ''));
        if ($lines === []) {
            return null;
        }

        try {
            $clean = RichText::clean(['type' => 'doc', 'content' => array_map(fn (string $line): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $line]]], $lines)]);
        } catch (InvalidRichText) {
            return null;
        }
        $id = (string) Str::ulid();
        $this->db->table('comments')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'task_id' => $taskId,
            'author_sub' => $authorSub ?? 'external:'.$source,
            'imported_from' => $source,
            'imported_author' => mb_substr($authorName, 0, 255),
            'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
            'version' => 1, 'created_at' => $createdAt ?? now(), 'updated_at' => $createdAt ?? now(),
        ]);

        return $id;
    }

    public function remove(WorkspaceContext $context, array $commentIds): void
    {
        foreach (array_chunk($commentIds, 1000) as $chunk) {
            $this->db->table('comments')->whereIn('id', $chunk)->whereNull('deleted_at')->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
        }
    }
}
