<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tasks\Domain\ClaudeProjectUrl;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * M7.14 (Figma 167:26650 + dev notes 1–4; owner decision: link only). A Claude (Team) project linked to
 * a ventTask project or task: a URL (https://claude.ai/project/<uuid> only) and an optional label.
 *
 * - One link per project / per task: linking again edits it ("Edit link…").
 * - Everyone who sees the subject sees the link; editors and up link, edit and unlink (rule 2: an
 *   invisible project or task — another workspace's, a private one — is 404). An archived project is
 *   read-only.
 * - Unlink has an Undo (rule 4, no confirmation dialog).
 * - Nothing here ever reaches out to Claude: no fetch, preview, icon or status (there is no API).
 * - Audit: ids only (the label is the members' text, the URL needs no second copy).
 */
final class ClaudeProjectLinks
{
    public const SUBJECTS = ['project', 'task'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly TaskAccess $tasks,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
    ) {}

    /** The subject's role for $context; 404 when they cannot see it. */
    public function role(WorkspaceContext $context, string $type, string $subjectId): ProjectRole
    {
        $role = match ($type) {
            'project' => $this->projects->roleFor($context, $subjectId),
            'task' => $this->tasks->roleForId($context, $subjectId),
            default => throw new InvalidArgumentException("Unknown Claude link subject {$type}."),
        };

        return $role ?? throw new ResourceNotFound;
    }

    /**
     * Links (or edits the link of) a project or task. The input is validated already. Saving the same
     * address and label again changes nothing and audits nothing (PUT is idempotent).
     *
     * @return array{link: object, created: bool}
     */
    public function link(WorkspaceContext $context, string $type, string $subjectId, string $url, ?string $label): array
    {
        if (! ClaudeProjectUrl::valid($url)) {
            throw new InvalidArgumentException('Not a Claude project URL.'); // the request validated it; never store anything else
        }
        $label = $label === null || trim($label) === '' ? null : trim($label);
        if ($label !== null && ! ClaudeProjectUrl::validLabel($label)) {
            throw new InvalidArgumentException('Not a plain-text label.'); // the request validated it
        }

        return $this->db->transaction(function () use ($context, $type, $subjectId, $url, $label): array {
            $this->mayEdit($context, $type, $subjectId);
            $column = self::column($type);
            // One per subject, also when two editors save at once (the partial unique index decides).
            $row = $this->db->selectOne(
                "insert into claude_project_links (id, workspace_id, {$column}, url, label, created_by, created_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now(), now())
                 on conflict ({$column}) where {$column} is not null
                 do update set url = excluded.url, label = excluded.label, updated_at = now()
                 where (claude_project_links.url, claude_project_links.label) is distinct from (excluded.url, excluded.label)
                 returning id, (xmax = 0) as inserted",
                [(string) Str::ulid(), $context->workspaceId, $subjectId, $url, $label, $context->sub],
            );
            if ($row === null) { // unchanged: nothing written, nothing to audit
                return ['link' => $this->find($type, $subjectId) ?? throw new ResourceNotFound, 'created' => false];
            }
            $created = (bool) $row->inserted;
            $this->audit->record($created ? 'claude_link.linked' : 'claude_link.updated', $context->workspaceId, $type, $subjectId, null, ['link_id' => trim((string) $row->id)], $context->sub);

            return ['link' => $this->find($type, $subjectId) ?? throw new ResourceNotFound, 'created' => $created];
        });
    }

    public function unlink(WorkspaceContext $context, string $type, string $subjectId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $type, $subjectId): IssuedUndo {
            $this->mayEdit($context, $type, $subjectId);
            $link = $this->db->table('claude_project_links')->where(self::column($type), $subjectId)->lockForUpdate()->first(['id', 'url', 'label']);
            if ($link === null) {
                throw new ResourceNotFound;
            }
            $this->db->table('claude_project_links')->where('id', $link->id)->delete();
            $this->audit->record('claude_link.unlinked', $context->workspaceId, $type, $subjectId, ['link_id' => trim((string) $link->id)], null, $context->sub);

            return $this->undo->issue(RestoreClaudeProjectLink::class, [
                'subject_type' => $type, 'subject_id' => $subjectId, 'url' => (string) $link->url, 'label' => $link->label,
            ]);
        });
    }

    /** The Undo of an unlink: the same address and label back — unless the subject was linked again meanwhile. */
    public function restore(WorkspaceContext $context, string $type, string $subjectId, string $url, ?string $label): void
    {
        if (! in_array($type, self::SUBJECTS, true) || ! ClaudeProjectUrl::valid($url)) {
            return;
        }
        // The same rule as linking: a label that would not pass today comes back without it.
        $label = $label !== null && trim($label) !== '' && ClaudeProjectUrl::validLabel(trim($label)) ? trim($label) : null;
        $this->db->transaction(function () use ($context, $type, $subjectId, $url, $label): void {
            $this->mayEdit($context, $type, $subjectId);
            $column = self::column($type);
            $row = $this->db->selectOne(
                "insert into claude_project_links (id, workspace_id, {$column}, url, label, created_by, created_at, updated_at)
                 values (?, ?, ?, ?, ?, ?, now(), now())
                 on conflict ({$column}) where {$column} is not null do nothing
                 returning id",
                [(string) Str::ulid(), $context->workspaceId, $subjectId, $url, $label, $context->sub],
            );
            if ($row !== null) {
                $this->audit->record('claude_link.restored', $context->workspaceId, $type, $subjectId, null, ['link_id' => trim((string) $row->id)], $context->sub);
            }
        });
    }

    /** The subject's link as stored, or null. */
    public function find(string $type, string $subjectId): ?object
    {
        return $this->db->table('claude_project_links')->where(self::column($type), $subjectId)
            ->first(['id', 'project_id', 'task_id', 'url', 'label', 'created_at', 'updated_at']);
    }

    private function mayEdit(WorkspaceContext $context, string $type, string $subjectId): void
    {
        if (! $this->role($context, $type, $subjectId)->canEditTasks()) {
            throw new Forbidden;
        }
    }

    private static function column(string $type): string
    {
        return match ($type) {
            'project' => 'project_id',
            'task' => 'task_id',
            default => throw new InvalidArgumentException("Unknown Claude link subject {$type}."),
        };
    }
}
