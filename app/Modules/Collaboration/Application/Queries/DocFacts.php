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

    /**
     * M7.2 (c): the project a page belongs to — also while it waits in the doc trash (a duplicated
     * page still shows the original's files until it is purged). Null only when there is no such row.
     */
    public function projectOf(string $docId): ?string
    {
        $project = $this->db->table('project_docs')->where('id', $docId)->value('project_id');

        return $project === null ? null : trim((string) $project);
    }

    /** M7.2 (c): a page's title — also while it is in the doc trash (an infected file's line names it). */
    public function titleOf(string $docId): ?string
    {
        $title = $this->db->table('project_docs')->where('id', $docId)->value('title');

        return $title === null ? null : (string) $title;
    }

    /** M7.2 (c): takes the page row's lock for the rest of the transaction (its files' count, Files). */
    public function lock(string $docId): void
    {
        $this->db->table('project_docs')->where('id', $docId)->lockForUpdate()->value('id');
    }

    /**
     * M7.2 (c): the file ids the page's saved body refers to (image and attachment nodes).
     *
     * @return list<string>
     */
    public function fileRefs(string $docId): array
    {
        $raw = $this->db->table('project_docs')->where('id', $docId)->value('body');

        return self::filesIn(is_string($raw) ? (array) json_decode($raw, true) : []);
    }

    /**
     * @param  array<mixed>  $node  a stored (allowlisted) Tiptap document
     * @return list<string>
     */
    public static function filesIn(array $node): array
    {
        $out = [];
        if (in_array($node['type'] ?? null, ['image', 'fileAttachment'], true) && is_string($node['attrs']['file'] ?? null)) {
            $out[] = $node['attrs']['file'];
        }
        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            if (is_array($child)) {
                $out = [...$out, ...self::filesIn($child)];
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * M7.2 (a): live pages (not in the trash) among these ids, with their project and title — for
     * "recently opened" (the caller still checks that the project is visible to the person).
     *
     * @param  list<string>  $ids
     * @return array<string, array{project_id: string, title: string}> id → facts
     */
    public function live(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn (string $id): bool => preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1));
        if ($ids === []) {
            return [];
        }

        return $this->db->table('project_docs')->whereIn('id', $ids)->whereNull('deleted_at')->get(['id', 'project_id', 'title'])
            ->mapWithKeys(fn (object $d): array => [trim((string) $d->id) => ['project_id' => trim((string) $d->project_id), 'title' => (string) $d->title]])->all();
    }

    /**
     * M6.13 review: the words around each person's first mention on the page — the block (paragraph,
     * heading, list item) that holds it, a window of at most $width characters around the mention
     * when the block is longer, "…" where it was cut. People not mentioned are left out.
     *
     * @param  list<string>  $subs
     * @return array<string, string> sub → excerpt
     */
    public function mentionExcerpts(string $docId, array $subs, int $width = 160): array
    {
        $raw = $this->db->table('project_docs')->where('id', $docId)->whereNull('deleted_at')->value('body');
        $body = is_string($raw) ? json_decode($raw, true) : null;
        $out = [];
        $walk = function (array $node) use (&$walk, &$out, $subs, $width): void {
            $children = array_values(array_filter(is_array($node['content'] ?? null) ? $node['content'] : [], 'is_array'));
            $text = '';
            $at = [];
            foreach ($children as $child) {
                $type = $child['type'] ?? null;
                if ($type === 'text') {
                    $text .= is_string($child['text'] ?? null) ? $child['text'] : '';
                } elseif ($type === 'mention') {
                    $id = $child['attrs']['id'] ?? null;
                    if (is_string($id)) {
                        $at[$id] ??= mb_strlen($text);
                    }
                    $text .= '@'.(is_string($child['attrs']['label'] ?? null) ? $child['attrs']['label'] : '');
                } elseif ($type === 'hardBreak') {
                    $text .= ' ';
                }
            }
            foreach ($at as $id => $position) {
                if (in_array((string) $id, $subs, true) && ! isset($out[(string) $id])) {
                    $out[(string) $id] = self::window($text, $position, $width);
                }
            }
            foreach ($children as $child) {
                $walk($child);
            }
        };
        if (is_array($body)) {
            $walk($body);
        }

        return $out;
    }

    private static function window(string $text, int $position, int $width): string
    {
        $length = mb_strlen($text);
        if ($length <= $width) {
            return trim((string) preg_replace('/\s+/u', ' ', $text));
        }
        $start = max(0, min($position - intdiv($width, 3), $length - $width));
        $slice = trim((string) preg_replace('/\s+/u', ' ', mb_substr($text, $start, $width)));

        return ($start > 0 ? '…' : '').$slice.($start + $width < $length ? '…' : '');
    }
}
