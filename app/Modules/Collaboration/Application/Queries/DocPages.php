<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.6 E2 (Figma 144:23628): a project's wiki — the page tree (two levels, in order), one page
 * with its last editor and time, its last 50 versions and one version's preview. Only for someone
 * who sees the project (rule 2); anything else is 404.
 */
final class DocPages
{
    public const VERSIONS = 50;

    /** H57 (7): how long a deleted page waits in the trash before the daily job removes it. */
    public const RETENTION_DAYS = 30;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly ProfileNames $names,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array{can_edit: bool}} the tree, depth-first (a page, then its subpages) */
    public function tree(WorkspaceContext $context, string $projectId): array
    {
        $role = $this->access->roleFor($context, $projectId) ?? throw new ResourceNotFound;
        $rows = $this->db->table('project_docs')->where('project_id', $projectId)->whereNull('deleted_at')
            ->orderBy('position')->orderBy('id')->get(['id', 'parent_id', 'title', 'position', 'updated_at', 'version']);
        $children = $rows->whereNotNull('parent_id')->groupBy('parent_id');
        $out = [];
        foreach ($rows->whereNull('parent_id') as $top) {
            $out[] = self::node($top);
            foreach ($children->get((string) $top->id, collect()) as $child) {
                $out[] = self::node($child);
            }
        }

        return ['data' => $out, 'meta' => ['can_edit' => $role->canEditTasks()]];
    }

    /**
     * H57 (7): the project's doc trash — pages deleted in the last 30 days, the soonest to go first.
     * Whoever may delete pages (editors and up) sees and restores them; a reader of the project 403.
     * A subpage deleted together with its page is part of that entry (its count), not a row of its own.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{retention_days: int, can_restore: bool}}
     */
    public function trash(WorkspaceContext $context, string $projectId): array
    {
        $role = $this->access->roleFor($context, $projectId) ?? throw new ResourceNotFound;
        if (! $role->canEditTasks()) {
            throw new Forbidden;
        }
        $rows = $this->db->table('project_docs')->where('project_id', $projectId)->whereNotNull('deleted_at')
            ->where('deleted_at', '>=', now()->subDays(self::RETENTION_DAYS))
            ->orderBy('deleted_at')->orderBy('id')->get(['id', 'parent_id', 'title', 'deleted_at', 'deleted_by']);
        $deletedAt = $rows->mapWithKeys(fn (object $r): array => [(string) $r->id => (string) $r->deleted_at])->all();
        $entries = $rows->filter(fn (object $r): bool => $r->parent_id === null || ($deletedAt[(string) $r->parent_id] ?? null) !== (string) $r->deleted_at);
        $subpages = $rows->filter(fn (object $r): bool => $r->parent_id !== null && ($deletedAt[(string) $r->parent_id] ?? null) === (string) $r->deleted_at)
            ->countBy(fn (object $r): string => (string) $r->parent_id)->all();
        $names = $this->names->of($entries->pluck('deleted_by')->filter()->map(fn ($s): string => (string) $s)->unique()->values()->all());

        return [
            'data' => $entries->map(fn (object $r): array => [
                'id' => (string) $r->id,
                'parent_id' => $r->parent_id === null ? null : (string) $r->parent_id,
                'title' => (string) $r->title,
                'subpages' => (int) ($subpages[(string) $r->id] ?? 0),
                'deleted_at' => self::iso($r->deleted_at),
                'deleted_by' => ['sub' => (string) $r->deleted_by, 'name' => $names[(string) $r->deleted_by] ?? ''],
                'expires_at' => (new DateTimeImmutable((string) $r->deleted_at))->modify('+'.self::RETENTION_DAYS.' days')->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
            ])->values()->all(),
            'meta' => ['retention_days' => self::RETENTION_DAYS, 'can_restore' => true],
        ];
    }

    /** Still within the 30 days of the trash (a page deleted at this moment). */
    public static function inTrash(string $deletedAt): bool
    {
        return new DateTimeImmutable($deletedAt) >= now()->subDays(self::RETENTION_DAYS)->toDateTimeImmutable();
    }

    /** @return array<string, mixed> one live page of a visible project */
    public function one(WorkspaceContext $context, string $docId): array
    {
        [$row, $role] = $this->visible($context, $docId);

        return $this->page($row, $role);
    }

    /** @return array<string, mixed> the page as its readers see it (also the 409's current state) */
    public function page(object $row, ProjectRole $role): array
    {
        $names = $this->names->of([(string) $row->updated_by]);

        return [
            ...self::node($row),
            'project_id' => (string) $row->project_id,
            'body' => json_decode((string) $row->body, true),
            'version' => (int) $row->version,
            'updated_by' => ['sub' => (string) $row->updated_by, 'name' => $names[(string) $row->updated_by] ?? ''],
            'can_edit' => $role->canEditTasks(),
        ];
    }

    /** @return list<array<string, mixed>> the last 50 versions, newest first, with author and time */
    public function versions(WorkspaceContext $context, string $docId): array
    {
        $this->visible($context, $docId);
        $rows = $this->db->table('project_doc_versions')->where('doc_id', $docId)->orderByDesc('version')->limit(self::VERSIONS)
            ->get(['id', 'version', 'title', 'author_sub', 'created_at']);
        $names = $this->names->of($rows->pluck('author_sub')->map(fn ($s): string => (string) $s)->unique()->values()->all());

        return $rows->map(fn (object $v): array => [
            'id' => (string) $v->id, 'version' => (int) $v->version, 'title' => (string) $v->title,
            'author' => ['sub' => (string) $v->author_sub, 'name' => $names[(string) $v->author_sub] ?? ''],
            'created_at' => self::iso($v->created_at),
        ])->values()->all();
    }

    /** @return array<string, mixed> one version with its body (the preview) */
    public function version(WorkspaceContext $context, string $docId, string $versionId): array
    {
        $this->visible($context, $docId);
        $v = $this->db->table('project_doc_versions')->where('id', $versionId)->where('doc_id', $docId)->first() ?? throw new ResourceNotFound;
        $names = $this->names->of([(string) $v->author_sub]);

        return [
            'id' => (string) $v->id, 'version' => (int) $v->version, 'title' => (string) $v->title, 'body' => json_decode((string) $v->body, true),
            'author' => ['sub' => (string) $v->author_sub, 'name' => $names[(string) $v->author_sub] ?? ''],
            'created_at' => self::iso($v->created_at),
        ];
    }

    /** @return array{0: object, 1: ProjectRole} a live page of a project the person sees */
    public function visible(WorkspaceContext $context, string $docId, bool $lock = false): array
    {
        $query = $this->db->table('project_docs')->where('id', $docId)->whereNull('deleted_at');
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        $role = $row === null ? null : $this->access->roleFor($context, (string) $row->project_id);
        if ($row === null || $role === null) {
            throw new ResourceNotFound;
        }

        return [$row, $role];
    }

    /** @return array<string, mixed> */
    private static function node(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'parent_id' => $row->parent_id === null ? null : (string) $row->parent_id,
            'title' => (string) $row->title,
            'position' => (int) $row->position,
            'updated_at' => self::iso($row->updated_at),
            // M6.10: the tree's Rename and Move to… send it as If-Match.
            'version' => (int) $row->version,
        ];
    }

    private static function iso(mixed $at): string
    {
        return (new DateTimeImmutable((string) $at))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
    }
}
