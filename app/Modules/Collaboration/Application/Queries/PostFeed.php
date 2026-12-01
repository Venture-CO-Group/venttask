<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Collaboration\Application\Actions\ProjectPosts;
use App\Modules\Files\Application\Queries\PostFiles;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\StatusHistory;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * M6.6 E1 (Figma 144:23287 + dev notes): a project's Messages feed — pinned posts on top, then the
 * newest first (older pages by cursor), each with its replies (one level), reactions and what the
 * viewer may do. The project's status updates (M6.3 N6) are part of it as "status" items, the
 * latest pinned until the next one. Only for someone who sees the project (rule 2).
 */
final class PostFeed
{
    private const PAGE = 30;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly ProfileNames $names,
        private readonly StatusHistory $status,
        private readonly PostFiles $files,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array{can_post: bool, can_pin: bool, followers: int, next_cursor: string|null}} */
    public function handle(WorkspaceContext $context, string $projectId, ?string $cursor = null): array
    {
        $role = $this->access->roleFor($context, $projectId) ?? throw new ResourceNotFound;
        [$beforeAt, $beforeId] = self::cursor($cursor);

        $pinned = $cursor === null
            ? $this->db->table('project_posts')->where('project_id', $projectId)->whereNull('deleted_at')->whereNotNull('pinned_at')->orderBy('pinned_at')->get()
            : collect();
        $rows = $this->db->table('project_posts')->where('project_id', $projectId)->whereNull('deleted_at')->whereNull('pinned_at')
            ->when($beforeAt !== null, fn ($q) => $q->whereRaw('(created_at, id) < (?, ?)', [$beforeAt, $beforeId]))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $next = $rows->count() > self::PAGE ? $rows->slice(self::PAGE - 1, 1)->first() : null;
        $rows = $rows->take(self::PAGE);

        $posts = $pinned->concat($rows);
        $ids = $posts->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $replies = $ids === [] ? collect() : $this->db->table('comments')->whereIn('post_id', $ids)->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->get()->groupBy('post_id');
        $statuses = $this->statuses($context, $projectId, $cursor === null, $beforeAt, $next === null ? null : (string) $next->created_at);
        $names = $this->names->of(array_values(array_unique([
            ...$posts->pluck('author_sub')->all(), ...$replies->flatten(1)->pluck('author_sub')->all(),
        ])));
        $reactions = $this->reactions($ids, (string) $context->sub);
        $files = $this->files->forPosts($ids, (string) $context->sub, $role);
        $shape = fn (object $p): array => [
            ...$this->post($p, $role, $context, $names, $reactions[(string) $p->id] ?? [], $replies->get((string) $p->id, collect())),
            'files' => $files[(string) $p->id] ?? [],
        ];

        // The newest status update leads, pinned until the next one; older ones fall in by date.
        $latest = ($statuses[0]['pinned'] ?? false) ? array_shift($statuses) : null;
        $items = $rows->map($shape)->concat($statuses)->sortByDesc(fn (array $i): string => $i['created_at'].'|'.$i['id'])->values()->all();

        return [
            'data' => [...($latest === null ? [] : [$latest]), ...$pinned->map($shape)->all(), ...$items],
            'meta' => [
                'can_post' => $role->canComment(),
                'can_pin' => $role->canManage(),
                'followers' => count(array_diff($this->status->followers($context, $projectId), [(string) $context->sub])),
                'next_cursor' => $next === null ? null : base64_encode($next->created_at.'|'.$next->id),
            ],
        ];
    }

    /** A live post (or, with $reply, a live reply's post) of a project the person sees — else 404. */
    public function ensureVisible(WorkspaceContext $context, string $id, bool $reply = false): void
    {
        $postId = $reply ? $this->db->table('comments')->where('id', $id)->whereNotNull('post_id')->whereNull('deleted_at')->value('post_id') : $id;
        $projectId = $postId === null ? null : $this->db->table('project_posts')->where('id', (string) $postId)->whereNull('deleted_at')->value('project_id');
        if ($projectId === null || $this->access->roleFor($context, (string) $projectId) === null) {
            throw new ResourceNotFound;
        }
    }

    /**
     * Status updates as feed items: on the first page the latest (pinned) and the ones inside the
     * page's time span; on later pages the ones inside theirs.
     *
     * @return list<array<string, mixed>>
     */
    private function statuses(WorkspaceContext $context, string $projectId, bool $first, ?string $before, ?string $after): array
    {
        $all = $this->status->for($context, $projectId)['data'];
        $out = [];
        foreach ($all as $i => $u) {
            $at = new DateTimeImmutable((string) $u['created_at']);
            $inside = ($before === null || $at < new DateTimeImmutable($before)) && ($after === null || $at >= new DateTimeImmutable($after));
            // The newest one is the pinned item of the first page, never repeated further down.
            if ($i === 0 ? ! $first : ! $inside) {
                continue;
            }
            $out[] = [
                'type' => 'status', 'id' => (string) $u['id'], 'status' => (string) $u['status'], 'body' => $u['body'],
                'author' => $u['author'], 'created_at' => (string) $u['created_at'], 'edited' => $u['edited_at'] !== null,
                'pinned' => $i === 0, 'reactions' => [], 'replies' => [],
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $names
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions
     * @param  Collection<int, object>  $replies
     * @return array<string, mixed>
     */
    private function post(object $p, ProjectRole $role, WorkspaceContext $context, array $names, array $reactions, Collection $replies): array
    {
        $mine = $p->author_sub === $context->sub;

        return [
            'type' => 'post',
            'id' => (string) $p->id,
            'author' => ['sub' => (string) $p->author_sub, 'name' => $names[(string) $p->author_sub] ?? ''],
            'body' => json_decode((string) $p->body, true),
            'created_at' => self::iso($p->created_at),
            'edited' => $p->edited_at !== null,
            'edited_at' => $p->edited_at === null ? null : self::iso($p->edited_at),
            'pinned' => $p->pinned_at !== null,
            'version' => (int) $p->version,
            'reactions' => $reactions,
            'replies' => $replies->map(fn (object $r): array => [
                'id' => (string) $r->id,
                'author' => ['sub' => (string) $r->author_sub, 'name' => $names[(string) $r->author_sub] ?? ''],
                'body' => json_decode((string) $r->body, true),
                'created_at' => self::iso($r->created_at),
                'edited' => $r->edited_at !== null,
                'edited_at' => $r->edited_at === null ? null : self::iso($r->edited_at),
                'version' => (int) $r->version,
                'can' => ['edit' => $r->author_sub === $context->sub && $role->canComment(), 'delete' => ($r->author_sub === $context->sub && $role->canComment()) || $role->canManage()],
            ])->values()->all(),
            'can' => [
                'edit' => $mine && $role->canComment(),
                'delete' => ($mine && $role->canComment()) || $role->canManage(),
                'pin' => $role->canManage(),
                'react' => $role->canComment(),
                'reply' => $role->canComment(),
            ],
        ];
    }

    /**
     * @param  list<string>  $postIds
     * @return array<string, list<array{emoji: string, count: int, mine: bool, people: list<string>}>>
     */
    private function reactions(array $postIds, string $me): array
    {
        if ($postIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->table('post_reactions')->whereIn('post_id', $postIds)
            ->selectRaw('post_id, emoji, count(*) as n, bool_or(sub = ?) as mine, min(created_at) as first, string_agg(sub, chr(10) order by created_at) as subs', [$me])
            ->groupBy('post_id', 'emoji')->orderBy('first')->get();
        $subs = [];
        foreach ($rows as $r) {
            $r->subs = array_slice(explode("\n", (string) $r->subs), 0, 10);
            array_push($subs, ...$r->subs);
        }
        // Figma 157:26146: the tooltip lists who reacted (the first ten).
        $names = $this->names->of(array_values(array_unique($subs)));
        foreach ($rows as $r) {
            if (in_array($r->emoji, [...ProjectPosts::EMOJI, ...ProjectPosts::LEGACY_EMOJI], true)) {
                $out[(string) $r->post_id][] = [
                    'emoji' => (string) $r->emoji, 'count' => (int) $r->n, 'mine' => (bool) $r->mine,
                    'people' => array_values(array_filter(array_map(fn (string $s): string => $names[$s] ?? '', $r->subs))),
                ];
            }
        }

        return $out;
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function cursor(?string $cursor): array
    {
        $decoded = $cursor === null ? false : base64_decode($cursor, true);
        if (! is_string($decoded) || ! str_contains($decoded, '|')) {
            return [null, null];
        }
        [$at, $id] = explode('|', $decoded, 2);

        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1 && strtotime($at) !== false ? [$at, $id] : [null, null];
    }

    private static function iso(mixed $at): string
    {
        return (new DateTimeImmutable((string) $at))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
    }
}
