<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Collaboration\Application\Actions\Comments;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Application\Queries\TaskCards;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * A task's timeline (spec 8.2, Figma 114:4199): comments and activity lines in time order, newest
 * page first (older pages by cursor), the pinned comments apart on top. A deleted comment keeps its
 * place without its body. Filter "comments" leaves the activity out.
 */
final class Timeline
{
    private const PAGE = 100;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly ProfileNames $names,
        private readonly TaskCards $cards,
    ) {}

    /** @return array{pinned: list<array<string, mixed>>, items: list<array<string, mixed>>, next_cursor: string|null, comment_count: int} */
    public function handle(WorkspaceContext $context, string $taskId, string $filter = 'all', ?string $cursor = null): array
    {
        $role = $this->tasks->roleForId($context, $taskId) ?? throw new ResourceNotFound;
        [$beforeAt, $beforeId] = $this->cursor($cursor);

        $comments = $this->db->table('comments')->where('task_id', $taskId)
            ->when($beforeAt, fn ($q) => $q->whereRaw('(created_at, id) < (?, ?)', [$beforeAt, $beforeId]))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE + 1)->get()
            ->map(fn (object $c): array => ['kind' => 'comment', 'row' => $c, 'at' => (string) $c->created_at, 'id' => (string) $c->id]);
        $activities = $filter === 'comments' ? collect() : $this->db->table('activities')->where('task_id', $taskId)
            ->when($beforeAt, fn ($q) => $q->whereRaw('(created_at, id) < (?, ?)', [$beforeAt, $beforeId]))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE + 1)->get()
            ->map(fn (object $a): array => ['kind' => 'activity', 'row' => $a, 'at' => (string) $a->created_at, 'id' => (string) $a->id]);

        // T9 "Mentioned in …": only for a viewer who may see the source task (its title included).
        $sources = $activities->filter(fn (array $e): bool => $e['row']->kind === 'task_ref')
            ->map(fn (array $e): string => (string) ((json_decode((string) $e['row']->data, true) ?: [])['after']['source'] ?? ''))
            ->filter(fn (string $id): bool => preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1)->unique()->values()->all();
        $seen = collect($sources === [] ? [] : $this->cards->of($context, $sources))->filter(fn (array $c): bool => ! $c['restricted'])->keyBy('id')->all();
        $activities = $activities->filter(function (array $e) use ($seen): bool {
            if ($e['row']->kind !== 'task_ref') {
                return true;
            }
            $source = (string) ((json_decode((string) $e['row']->data, true) ?: [])['after']['source'] ?? '');

            return isset($seen[$source]);
        });

        $merged = $comments->concat($activities)->sortByDesc(fn (array $e): string => $e['at'].'|'.$e['id'])->values();
        $page = $merged->take(self::PAGE);
        $next = $merged->count() > self::PAGE ? $page->last() : null;

        $pinned = $this->db->table('comments')->where('task_id', $taskId)->whereNotNull('pinned_at')->whereNull('deleted_at')->orderBy('pinned_at')->get();
        $all = $page->pluck('row')->concat($pinned);
        $people = $this->names->of(array_values(array_unique(array_filter([
            ...$all->pluck('author_sub')->all(), ...$all->pluck('actor_sub')->all(),
            ...$page->filter(fn ($e) => $e['kind'] === 'activity')->flatMap(fn ($e) => $this->subsIn($e['row']))->all(),
        ], 'is_string'))));
        $reactions = $this->reactions($all->filter(fn ($r) => isset($r->author_sub))->pluck('id')->map(fn ($id): string => (string) $id)->all(), $context->sub);

        $view = fn (array $e): array => $e['kind'] === 'comment'
            ? $this->comment($e['row'], $people, $reactions, $context, $role->canManage(), $role->canEditTasks(), $role->canComment())
            : $this->activity($e['row'], $people, $seen);

        return [
            'pinned' => $pinned->map(fn (object $c): array => $this->comment($c, $people, $reactions, $context, $role->canManage(), $role->canEditTasks(), $role->canComment()))->all(),
            'items' => $page->reverse()->values()->map($view)->all(), // oldest first, as read
            'next_cursor' => $next ? base64_encode($next['at'].'|'.$next['id']) : null,
            'comment_count' => (int) $this->db->table('comments')->where('task_id', $taskId)->whereNull('deleted_at')->count(),
        ];
    }

    /**
     * @param  array<string, string>  $people
     * @param  array<string, list<array{emoji: string, count: int, mine: bool}>>  $reactions
     * @return array<string, mixed>
     */
    private function comment(object $c, array $people, array $reactions, WorkspaceContext $context, bool $manage, bool $edit, bool $comment): array
    {
        $deleted = $c->deleted_at !== null;
        $mine = $c->author_sub === $context->sub;

        return [
            'type' => 'comment',
            'id' => (string) $c->id,
            // spec 11.3: an imported comment keeps its author's original name; one who is not a member is "external".
            'author' => ['sub' => (string) $c->author_sub, 'name' => $people[(string) $c->author_sub] ?? (string) ($c->imported_author ?? '')],
            'imported' => isset($c->imported_from) ? ['from' => (string) $c->imported_from, 'external' => str_starts_with((string) $c->author_sub, 'external:')] : null,
            // M7.12: inserted by its author from an AI summary ("AI-assisted").
            'ai_assisted' => (bool) ($c->ai_assisted ?? false),
            'body' => $deleted ? null : json_decode((string) $c->body, true),
            'deleted' => $deleted,
            'edited' => $c->edited_at !== null,
            'pinned' => $c->pinned_at !== null,
            'version' => (int) $c->version,
            'created_at' => $this->iso($c->created_at),
            'reactions' => $deleted ? [] : ($reactions[(string) $c->id] ?? []),
            'can' => ['edit' => ! $deleted && $mine, 'delete' => ! $deleted && ($mine || $manage), 'pin' => ! $deleted && $edit, 'react' => ! $deleted && $comment],
        ];
    }

    /**
     * @param  array<string, string>  $people
     * @param  array<string, array<string, mixed>>  $sources  visible source tasks of "Mentioned in …" lines
     * @return array<string, mixed>
     */
    private function activity(object $a, array $people, array $sources = []): array
    {
        $data = json_decode((string) $a->data, true) ?: [];
        $source = $a->kind === 'task_ref' ? ($sources[(string) ($data['after']['source'] ?? '')] ?? null) : null;

        return [
            'type' => 'activity',
            'id' => (string) $a->id,
            'actor' => ['sub' => (string) $a->actor_sub, 'name' => $people[(string) $a->actor_sub] ?? ''],
            'kind' => (string) $a->kind,
            'before' => $data['before'] ?? null,
            'after' => $data['after'] ?? null,
            'description' => (bool) ($data['description'] ?? false),
            'people' => array_intersect_key($people, array_flip($this->subsIn($a))),
            'created_at' => $this->iso($a->created_at),
            // M6.10 (Figma 153:25934): "… mentioned this task in “title” (task)" — today a task is the only source.
            ...($source === null ? [] : ['source' => ['id' => (string) $source['id'], 'title' => (string) $source['title'], 'kind' => 'task']]),
            // M6.9: a line the AI assistant's plan wrote ("with ventTask AI on behalf of …").
            ...($a->kind === 'assistant' ? ['created' => (bool) ($data['created'] ?? false)] : []),
            // M7.8 (ADR-0022): a line an automation rule wrote on behalf of its creator ("Automation “name”").
            ...(is_array($data['automation'] ?? null) ? ['automation' => ['name' => (string) ($data['automation']['name'] ?? '')]] : []),
        ];
    }

    /** @return list<string> the subs an activity names (assignees), for their names */
    private function subsIn(object $a): array
    {
        $data = json_decode((string) $a->data, true) ?: [];

        // M7.2a: a change of the list names everyone on it before and after.
        $lists = [...(array) ($data['before']['assignees'] ?? []), ...(array) ($data['after']['assignees'] ?? [])];

        return array_values(array_filter([$data['before']['assignee_sub'] ?? null, $data['after']['assignee_sub'] ?? null, ...$lists], 'is_string'));
    }

    /**
     * @param  list<string>  $commentIds
     * @return array<string, list<array{emoji: string, count: int, mine: bool}>>
     */
    private function reactions(array $commentIds, string $me): array
    {
        if ($commentIds === []) {
            return [];
        }
        $out = [];
        $rows = $this->db->table('comment_reactions')->whereIn('comment_id', $commentIds)
            ->selectRaw('comment_id, emoji, count(*) as n, bool_or(sub = ?) as mine, min(created_at) as first', [$me])
            ->groupBy('comment_id', 'emoji')->orderBy('first')->get();
        foreach ($rows as $r) {
            if (in_array($r->emoji, Comments::EMOJI, true)) {
                $out[(string) $r->comment_id][] = ['emoji' => (string) $r->emoji, 'count' => (int) $r->n, 'mine' => (bool) $r->mine];
            }
        }

        return $out;
    }

    /** @return array{0: string|null, 1: string|null} */
    private function cursor(?string $cursor): array
    {
        $decoded = $cursor === null ? false : base64_decode($cursor, true);
        if (! is_string($decoded) || ! str_contains($decoded, '|')) {
            return [null, null];
        }
        [$at, $id] = explode('|', $decoded, 2);

        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1 && strtotime($at) !== false ? [$at, $id] : [null, null];
    }

    private function iso(mixed $at): string
    {
        return (new \DateTimeImmutable((string) $at))->format(DATE_ATOM);
    }
}
