<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Application\Support\Positions;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Contracts\SectionContents;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use App\Modules\Projects\Domain\Models\Section;
use App\Modules\Projects\Domain\SectionNotEmpty;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/** Sections of a project (= board columns): add, rename, reorder, done column, delete. Project admins. */
final class ManageSections
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly SectionContents $contents,
        private readonly UndoTokens $undo,
    ) {}

    /** @param  array{name: string, is_done_column?: bool, wip_limit?: int|null, after_id?: string|null, before_id?: string|null}  $data */
    public function create(WorkspaceContext $context, string $projectId, array $data): Section
    {
        return $this->db->transaction(function () use ($context, $projectId, $data): Section {
            $this->authorize($context, $projectId);
            $this->lock($projectId);

            $section = Section::query()->create([
                'workspace_id' => $context->workspaceId,
                'project_id' => $projectId,
                'name' => $data['name'],
                'is_done_column' => $data['is_done_column'] ?? false,
                'wip_limit' => $data['wip_limit'] ?? null,
                'position' => Positions::place($this->siblings($projectId), $data['after_id'] ?? null, $data['before_id'] ?? null),
            ]);
            $this->record($context, 'section.created', $section, null, $section->only(['name', 'is_done_column']));

            return $section;
        });
    }

    /** @param  array{name?: string, is_done_column?: bool, wip_limit?: int|null, after_id?: string|null, before_id?: string|null}  $data */
    public function update(WorkspaceContext $context, string $sectionId, array $data): Section
    {
        return $this->db->transaction(function () use ($context, $sectionId, $data): Section {
            $section = $this->find($context, $sectionId);
            $this->lock($section->project_id);
            $before = $section->only(['name', 'is_done_column', 'wip_limit', 'position']);

            $section->fill(array_intersect_key($data, array_flip(['name', 'is_done_column', 'wip_limit'])));
            if (array_key_exists('after_id', $data) || array_key_exists('before_id', $data)) {
                $section->position = Positions::place(
                    $this->siblings($section->project_id)->where('id', '<>', $section->id),
                    $data['after_id'] ?? null,
                    $data['before_id'] ?? null,
                );
            }
            $section->save();
            $this->record($context, 'section.updated', $section, $before, $section->only(['name', 'is_done_column', 'wip_limit', 'position']));

            return $section;
        });
    }

    /** An empty section (trashed tasks count too: they come back into it); Undo restores it as it was. */
    public function delete(WorkspaceContext $context, string $sectionId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $sectionId): IssuedUndo {
            $section = $this->find($context, $sectionId);
            if ($this->contents->hasTasks($section->id)) {
                throw new SectionNotEmpty;
            }
            $snapshot = $section->only(['id', 'project_id', 'name', 'position', 'is_done_column', 'wip_limit']);
            $section->delete();
            $this->record($context, 'section.deleted', $section, $snapshot, null);

            return $this->undo->issue(RestoreSection::class, $snapshot);
        });
    }

    /** @param  array{id: string, project_id: string, name: string, position: string, is_done_column: bool, wip_limit: int|null}  $snapshot */
    public function restore(WorkspaceContext $context, array $snapshot): Section
    {
        return $this->db->transaction(function () use ($context, $snapshot): Section {
            $this->authorize($context, $snapshot['project_id']);
            $this->lock($snapshot['project_id']);
            $section = Section::query()->create(['workspace_id' => $context->workspaceId, ...$snapshot]);
            $this->record($context, 'section.restored', $section, null, $snapshot);

            return $section;
        });
    }

    private function find(WorkspaceContext $context, string $sectionId): Section
    {
        $section = Section::query()->whereKey($sectionId)->lockForUpdate()->first();
        if ($section === null) {
            throw new ResourceNotFound;
        }
        $this->authorize($context, $section->project_id);

        return $section;
    }

    private function authorize(WorkspaceContext $context, string $projectId): void
    {
        $role = $this->access->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }
    }

    private function siblings(string $projectId): Builder
    {
        return $this->db->table('sections')->where('project_id', $projectId);
    }

    /** One writer per project's section order at a time (Positions reads, then writes). */
    private function lock(string $projectId): void
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:sections:'.$projectId]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function record(WorkspaceContext $context, string $action, Section $section, ?array $before, ?array $after): void
    {
        $this->audit->record($action, $context->workspaceId, 'section', $section->id, $before, $after, $context->sub);
        $this->outbox->record(new ProjectChanged('sections', (string) $context->workspaceId, $section->project_id, $context->sub));
    }
}
