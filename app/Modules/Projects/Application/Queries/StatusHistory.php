<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Domain\ProjectStatus;
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.3 N6: a project's status updates (newest first, with author and date), its followers — the
 * people a new update is told to — and the projects whose admins get the weekly reminder.
 * Followers: the project's explicit members and whoever starred it, who can see it today.
 */
final class StatusHistory
{
    public const PAGE = 50;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly ProfileNames $names,
        private readonly MembershipRole $members,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array{followers: int, can_post: bool}} */
    public function for(WorkspaceContext $context, string $projectId): array
    {
        $role = $this->access->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        $rows = $this->db->table('project_status_updates')->where('project_id', $projectId)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE)->get();
        $names = $this->names->of($rows->pluck('author_sub')->map(fn ($s): string => (string) $s)->unique()->values()->all());
        $now = now()->toDateTimeImmutable();

        return [
            'data' => $rows->map(fn (object $r): array => [
                ...self::shape($r, $names),
                'can_edit' => $r->author_sub === $context->sub && $role->canEditTasks() && self::editable($r, $now),
                'can_delete' => ($r->author_sub === $context->sub && $role->canEditTasks()) || $role->canManage(),
            ])->values()->all(),
            'meta' => ['followers' => count(array_diff($this->followers($context, $projectId), [$context->sub])), 'can_post' => $role->canManage()],
        ];
    }

    /** @return array<string, mixed>|null one update (in the current scope), for the author's answer */
    public function one(string $updateId): ?array
    {
        $row = $this->db->table('project_status_updates')->where('id', $updateId)->first();
        if ($row === null) {
            return null;
        }
        $names = $this->names->of([(string) $row->author_sub]);

        return [...self::shape($row, $names), 'can_edit' => self::editable($row, now()->toDateTimeImmutable()), 'can_delete' => true];
    }

    /**
     * Who hears a new update: explicit members and those who starred it, who still see the project.
     * The caller drops the author and anyone who muted the project (Notify). M6.10 extra 6 (Figma
     * 160:26609): the one who created it is a member (its admin) — they follow it only while
     * $followsOwn says they follow the projects they create (the Notifications setting, on by
     * default), or when they starred it.
     *
     * @param  (callable(string): bool)|null  $followsOwn
     * @return list<string>
     */
    public function followers(WorkspaceContext $context, string $projectId, ?callable $followsOwn = null): array
    {
        $starred = $this->db->table('favorites')->where('project_id', $projectId)->pluck('sub')->map(fn ($s): string => (string) $s)->all();
        $subs = $this->db->table('project_members')->where('project_id', $projectId)->pluck('sub')
            ->map(fn ($s): string => (string) $s)->merge($starred)->unique()->values()->all();
        if ($followsOwn !== null) {
            $creator = $this->db->table('projects')->where('id', $projectId)->value('created_by');
            if (is_string($creator) && ! in_array($creator, $starred, true) && ! $followsOwn($creator)) {
                $subs = array_values(array_diff($subs, [$creator]));
            }
        }
        if ($subs === []) {
            return [];
        }
        $out = [];
        foreach ($subs as $sub) {
            $role = $this->members->of($sub, (string) $context->workspaceId);
            if ($role !== null && $this->access->roleFor(WorkspaceContext::scoped($sub, (string) $context->workspaceId, $role), $projectId) !== null) {
                $out[] = $sub;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Projects of the current workspace whose admins are reminded this week: live, not archived, not
     * complete, the reminder on, and no update in the last 7 days. Recipients: the explicit project
     * admins (none: the one who created it).
     *
     * @return list<array{project_id: string, name: string, admins: list<string>}>
     */
    public function reminderDue(DateTimeImmutable $now): array
    {
        $since = $now->modify('-7 days')->format(DATE_ATOM);
        $rows = $this->db->select(
            "select p.id, p.name, p.created_by,
                    coalesce((select array_to_json(array_agg(pm.sub order by pm.sub)) from project_members pm where pm.project_id = p.id and pm.role = 'admin'), '[]') as admins
               from projects p
              where p.deleted_at is null and p.archived_at is null and p.status_reminders
                and (p.status is null or p.status <> 'complete')
                and p.created_at < ?
                and not exists (select 1 from project_status_updates u where u.project_id = p.id and u.deleted_at is null and u.created_at >= ?)
              order by p.id",
            [$since, $since],
        );

        return array_map(function (object $r): array {
            $admins = array_values(array_filter((array) json_decode((string) $r->admins, true), 'is_string'));

            return ['project_id' => (string) $r->id, 'name' => (string) $r->name, 'admins' => $admins !== [] ? $admins : [(string) $r->created_by]];
        }, $rows);
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private static function shape(object $r, array $names): array
    {
        return [
            'id' => (string) $r->id,
            'project_id' => (string) $r->project_id,
            'status' => (string) $r->status,
            'body' => json_decode((string) $r->body, true),
            'author' => ['sub' => (string) $r->author_sub, 'name' => $names[(string) $r->author_sub] ?? ''],
            'created_at' => (new DateTimeImmutable((string) $r->created_at))->format(DATE_ATOM),
            'edited_at' => $r->edited_at === null ? null : (new DateTimeImmutable((string) $r->edited_at))->format(DATE_ATOM),
        ];
    }

    private static function editable(object $r, DateTimeImmutable $now): bool
    {
        return (new DateTimeImmutable((string) $r->created_at))->modify('+'.ProjectStatus::EDIT_MINUTES.' minutes') >= $now;
    }
}
