<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.12 (spec 18): deleted workspaces. Nobody reaches one through the normal scope any more; only its
 * owner (the membership row with role owner, kept until the purge) sees it here, for the 30-day window
 * in which they may export or restore it. The context handed out is computed on the server from that
 * membership (rule 1) — never from the client.
 */
final class DeletedWorkspaces
{
    /** spec 18: the export window after a workspace is deleted; then everything is erased. */
    public const DAYS = 30;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<array{id: string, slug: string, name: string, deleted_at: string, purge_after: string}> */
    public function ownedBy(string $sub): array
    {
        return array_map(fn (object $row): array => [
            'id' => (string) $row->workspace_id,
            'slug' => (string) $row->slug,
            'name' => (string) $row->name,
            'deleted_at' => self::iso((string) $row->deleted_at),
            'purge_after' => self::purgeAfter((string) $row->deleted_at),
        ], $this->rows($sub));
    }

    /**
     * The owner's context in one deleted (not yet purged) workspace; null = not theirs, not deleted,
     * already purged or unknown — the caller answers 404.
     *
     * @return array{context: WorkspaceContext, plan: string, created_by_sub: string|null}|null
     */
    public function forOwner(string $sub, string $workspaceId): ?array
    {
        foreach ($this->rows($sub) as $row) {
            if ((string) $row->workspace_id === $workspaceId) {
                return [
                    'context' => WorkspaceContext::scoped($sub, $workspaceId, 'owner'),
                    'plan' => (string) $row->plan,
                    'created_by_sub' => $row->created_by_sub === null ? null : (string) $row->created_by_sub,
                ];
            }
        }

        return null;
    }

    /**
     * Every deleted workspace not yet erased — for the scheduled jobs on the owner connection, which
     * must skip them (an erased one has no rows left to act on).
     *
     * @return list<string>
     */
    public function ids(ConnectionInterface $owner): array
    {
        return $owner->table('workspaces')->whereNotNull('deleted_at')->whereNull('purged_at')->pluck('id')->map(fn ($id): string => trim((string) $id))->all();
    }

    /** When the purge may erase a workspace deleted at $deletedAt (ISO 8601, UTC). */
    public static function purgeAfter(string $deletedAt): string
    {
        return (new DateTimeImmutable($deletedAt))->setTimezone(new DateTimeZone('UTC'))->modify('+'.self::DAYS.' days')->format('Y-m-d\TH:i:s\Z');
    }

    private static function iso(string $at): string
    {
        return (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** @return list<object{workspace_id: string, slug: string, name: string, plan: string, created_by_sub: string|null, deleted_at: string}> */
    private function rows(string $sub): array
    {
        // Past the window the workspace waits only for the purge: no export, no restore any more.
        /** @var list<object{workspace_id: string, slug: string, name: string, plan: string, created_by_sub: string|null, deleted_at: string}> */
        return $this->db->select(
            'select workspace_id, slug, name, plan, created_by_sub, deleted_at from venttask_deleted_workspaces_of(?) where deleted_at > ?',
            [$sub, now()->subDays(self::DAYS)],
        );
    }
}
