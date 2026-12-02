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
