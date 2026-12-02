<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Collaboration\Application\Queries\DocFacts;
use App\Modules\Collaboration\Application\Queries\DocPages;
use App\Modules\Collaboration\Domain\Events\ProjectDocChanged;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\DocTemplateContent;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Application\Queries\WorkspaceMembers;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M6.6 E2 (spec 23.6, Figma 144:23628 + dev notes): a project's wiki. Editors and up create, save,
 * move and delete pages; everyone who sees the project reads them (rule 2). Two levels deep. A save
 * carries If-Match (rule 7): a stale one is 409 with the current page (the client's compare view).
 * Every save is a version (the last 50 kept); restoring one is a new save, undoable; delete takes
 * the subpages too, with Undo (rule 4). No realtime co-editing (CRDT is M7).
 *
 * M6.13 (owner decisions 2026-12-01, H57): a save tells who is newly @-mentioned against the previous
 * version (the Notifications module decides who may hear it — rule 2); a deleted page waits in the
 * project's doc trash for 30 days and comes back from there with the subpages deleted with it.
 *
 * M7.2 (b): a new page may start from a template (built-in, the workspace's or this project's) — its
 * body (never a file) at v1, under the title given.
 */
final class ProjectDocs
{
    private const EMPTY = ['type' => 'doc', 'content' => [['type' => 'paragraph']]];

    /** M7.2 (c): at most this many images and attachments on one page (Figma 167:26654 dev note 4). */
    public const MAX_FILES = 20;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $access,
        private readonly DocPages $pages,
        private readonly WorkspaceMembers $members,
        private readonly AuditLog $audit,
        private readonly Outbox $outbox,
        private readonly UndoTokens $undo,
        private readonly DocTemplateContent $templates,
    ) {}

    /** @return array<string, mixed> the new page — empty, or (M7.2) a template's body */
    public function create(WorkspaceContext $context, string $projectId, string $title, ?string $parentId, ?string $template = null, string $locale = 'en'): array
    {
        $role = $this->writer($context, $projectId);

        return $this->db->transaction(function () use ($context, $projectId, $title, $parentId, $role, $template, $locale): array {
            if ($parentId !== null) {
                $this->parent($projectId, $parentId);
            }
            $body = self::EMPTY;
            $text = '';
            if ($template !== null) {
                $clean = RichText::clean($this->templates->for($context, $projectId, $template, $locale)['body'], [], true, $context->workspaceId, page: true);
                $body = $clean->document;
                $text = $clean->text;
            }
            $position = (int) $this->siblings($projectId, $parentId)->max('position') + 1;
            $id = (string) Str::ulid();
            $this->db->table('project_docs')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'parent_id' => $parentId,
                'title' => $title, 'body' => json_encode($body, JSON_THROW_ON_ERROR), 'body_text' => $text, 'position' => $position,
                'created_by' => $context->sub, 'updated_by' => $context->sub, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->snapshot($context, $id, 1, $title, $body);
            $this->audit->record('doc.created', $context->workspaceId, 'project_doc', $id, null, ['project_id' => $projectId, ...($template !== null ? ['template' => $template] : [])], $context->sub);
            $this->outbox->record(new ProjectDocChanged('created', (string) $context->workspaceId, $projectId, [$id], (string) $context->sub));

            return $this->pages->page($this->db->table('project_docs')->where('id', $id)->first() ?? throw new ResourceNotFound, $role);
        });
    }

    /**
     * @param  array{title?: string, body?: array<mixed>}  $changes
     * @return array<string, mixed> the saved page
     */
    public function save(WorkspaceContext $context, string $docId, int $version, array $changes): array
    {
        return $this->db->transaction(function () use ($context, $docId, $version, $changes): array {
            [$row, $role] = $this->pages->visible($context, $docId, lock: true);
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            if ((int) $row->version !== $version) {
                throw new VersionConflict($this->pages->page($row, $role), (int) $row->version);
            }

            return $this->write($context, $row, $role, $changes['title'] ?? (string) $row->title, $changes['body'] ?? (array) json_decode((string) $row->body, true), 'doc.saved', tell: true);
        });
    }

    /** @return array{page: array<string, mixed>, undo: IssuedUndo} a version's title and body as a new save */
    public function restoreVersion(WorkspaceContext $context, string $docId, string $versionId, int $version): array
    {
        return $this->db->transaction(function () use ($context, $docId, $versionId, $version): array {
            [$row, $role] = $this->pages->visible($context, $docId, lock: true);
            $old = $this->db->table('project_doc_versions')->where('id', $versionId)->where('doc_id', $docId)->first() ?? throw new ResourceNotFound;
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            if ((int) $row->version !== $version) {
                throw new VersionConflict($this->pages->page($row, $role), (int) $row->version);
            }
            $before = $this->db->table('project_doc_versions')->where('doc_id', $docId)->where('version', (int) $row->version)->value('id');
            $page = $this->write($context, $row, $role, (string) $old->title, (array) json_decode((string) $old->body, true), 'doc.version_restored');

            return ['page' => $page, 'undo' => $this->undo->issue(RevertProjectDoc::class, ['doc_id' => $docId, 'version_id' => (string) $before])];
        });
    }

    /** The Undo of a restore: the content from before it, as one more save (whoever saved since). */
    public function revert(WorkspaceContext $context, string $docId, string $versionId): void
    {
        $this->db->transaction(function () use ($context, $docId, $versionId): void {
            [$row, $role] = $this->pages->visible($context, $docId, lock: true);
            $old = $this->db->table('project_doc_versions')->where('id', $versionId)->where('doc_id', $docId)->first();
            if ($old === null) {
                return; // pruned meanwhile: nothing to go back to
            }
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            $this->write($context, $row, $role, (string) $old->title, (array) json_decode((string) $old->body, true), 'doc.restore_undone');
        });
    }

    /**
     * M6.10 (extra 8, Figma 157:26356): a copy of the page right after it, at its level — a top
     * page with its subpages (still two levels). Each copy starts its own history at v1.
     *
     * @return array<string, mixed> the copy
     */
    public function duplicate(WorkspaceContext $context, string $docId, string $title): array
    {
        return $this->db->transaction(function () use ($context, $docId, $title): array {
            [$row, $role] = $this->pages->visible($context, $docId, lock: true);
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            $projectId = (string) $row->project_id;
            $parentId = $row->parent_id === null ? null : (string) $row->parent_id;
            $copyId = $this->copy($context, $row, $parentId, $title);
            $ids = $this->siblings($projectId, $parentId)->reject(fn (object $s): bool => (string) $s->id === $copyId)->pluck('id')->map(fn ($id): string => (string) $id)->all();
            array_splice($ids, (int) array_search($docId, $ids, true) + 1, 0, [$copyId]);
            $this->renumber($ids);
            $copies = [$copyId];
            if ($parentId === null) {
                foreach ($this->db->table('project_docs')->where('parent_id', $docId)->whereNull('deleted_at')->orderBy('position')->orderBy('id')->get() as $child) {
                    $copies[] = $this->copy($context, $child, $copyId, (string) $child->title);
                }
            }
            $this->audit->record('doc.duplicated', $context->workspaceId, 'project_doc', $copyId, null, ['source' => $docId, 'pages' => $copies], $context->sub);
            $this->outbox->record(new ProjectDocChanged('created', (string) $context->workspaceId, $projectId, $copies, (string) $context->sub));

            return $this->pages->page($this->db->table('project_docs')->where('id', $copyId)->first() ?? throw new ResourceNotFound, $role);
        });
    }

    /** Moves a page among its siblings or under another top page (or to the top level). M6.10: an If-Match version, when sent, must be the page's. */
    public function move(WorkspaceContext $context, string $docId, ?string $parentId, int $position, ?int $version = null): void
    {
        $this->db->transaction(function () use ($context, $docId, $parentId, $position, $version): void {
            [$row, $role] = $this->pages->visible($context, $docId, lock: true);
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            if ($version !== null && (int) $row->version !== $version) {
                throw new VersionConflict($this->pages->page($row, $role), (int) $row->version);
            }
            $projectId = (string) $row->project_id;
            if ($parentId !== null) {
                if ($parentId === $docId || $this->db->table('project_docs')->where('parent_id', $docId)->whereNull('deleted_at')->exists()) {
                    throw ValidationException::withMessages(['parent_id' => 'errors.doc_too_deep']);
                }
                $this->parent($projectId, $parentId);
            }
            $old = $row->parent_id === null ? null : (string) $row->parent_id;
            $this->renumber($this->siblings($projectId, $old)->reject(fn (object $s): bool => (string) $s->id === $docId)->pluck('id')->all());
            $ids = $this->siblings($projectId, $parentId)->reject(fn (object $s): bool => (string) $s->id === $docId)->pluck('id')->all();
            array_splice($ids, max(0, min($position, count($ids))), 0, [$docId]);
            $this->db->table('project_docs')->where('id', $docId)->update(['parent_id' => $parentId, 'updated_at' => now()]);
            $this->renumber($ids);
            $this->audit->record('doc.moved', $context->workspaceId, 'project_doc', $docId, ['parent_id' => $old], ['parent_id' => $parentId, 'position' => $position], $context->sub);
            $this->outbox->record(new ProjectDocChanged('moved', (string) $context->workspaceId, $projectId, [$docId], (string) $context->sub));
        });
    }

    public function delete(WorkspaceContext $context, string $docId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $docId): IssuedUndo {
            [$row, $role] = $this->pages->visible($context, $docId, lock: true);
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            $ids = [$docId, ...$this->db->table('project_docs')->where('parent_id', $docId)->whereNull('deleted_at')->pluck('id')->map(fn ($id): string => (string) $id)->all()];
            $this->db->table('project_docs')->whereIn('id', $ids)->update(['deleted_at' => now(), 'deleted_by' => $context->sub]);
            $this->audit->record('doc.deleted', $context->workspaceId, 'project_doc', $docId, null, ['pages' => $ids], $context->sub);
            $this->outbox->record(new ProjectDocChanged('deleted', (string) $context->workspaceId, (string) $row->project_id, $ids, (string) $context->sub));

            return $this->undo->issue(RestoreProjectDoc::class, ['project_id' => (string) $row->project_id, 'ids' => $ids]);
        });
    }

    /** @param  list<string>  $ids  the Undo of a delete: the page and its subpages come back */
    public function undelete(WorkspaceContext $context, string $projectId, array $ids): void
    {
        $this->db->transaction(function () use ($context, $projectId, $ids): void {
            $this->writer($context, $projectId);
            $this->db->table('project_docs')->whereIn('id', $ids)->where('project_id', $projectId)->update(['deleted_at' => null, 'deleted_by' => null]);
            $this->audit->record('doc.restored', $context->workspaceId, 'project_doc', $ids[0] ?? '', null, ['pages' => $ids], $context->sub);
            $this->outbox->record(new ProjectDocChanged('restored', (string) $context->workspaceId, $projectId, $ids, (string) $context->sub));
        });
    }

    /**
     * H57 (7): a page back from the project's doc trash (within 30 days), with the subpages deleted
     * together with it. A subpage whose page is still in the trash, or is no longer a top page, comes back at the top level.
     *
     * @return array<string, mixed> the restored page
     */
    public function restoreFromTrash(WorkspaceContext $context, string $docId): array
    {
        return $this->db->transaction(function () use ($context, $docId): array {
            $row = $this->db->table('project_docs')->where('id', $docId)->whereNotNull('deleted_at')->lockForUpdate()->first();
            $role = $row === null ? null : $this->access->roleFor($context, (string) $row->project_id);
            if ($row === null || $role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
            if (! DocPages::inTrash((string) $row->deleted_at)) {
                throw new ResourceNotFound; // past the 30 days: gone for good, whatever the purge job says
            }
            $projectId = (string) $row->project_id;
            $parentId = $row->parent_id === null ? null : (string) $row->parent_id;
            // Its page must be live and still a top page (two levels only; review S1: it may have moved under another page).
            if ($parentId !== null && ! $this->db->table('project_docs')->where('id', $parentId)->whereNull('deleted_at')->whereNull('parent_id')->exists()) {
                $parentId = null;
            }
            $ids = [$docId, ...$this->db->table('project_docs')->where('parent_id', $docId)->where('deleted_at', $row->deleted_at)
                ->pluck('id')->map(fn ($id): string => (string) $id)->all()];
            $this->db->table('project_docs')->where('id', $docId)->update([
                'parent_id' => $parentId, 'position' => (int) $this->siblings($projectId, $parentId)->max('position') + 1, 'updated_at' => now(),
            ]);
            $this->db->table('project_docs')->whereIn('id', $ids)->update(['deleted_at' => null, 'deleted_by' => null]);
            $this->audit->record('doc.restored', $context->workspaceId, 'project_doc', $docId, null, ['pages' => $ids, 'from' => 'trash'], $context->sub);
            $this->outbox->record(new ProjectDocChanged('restored', (string) $context->workspaceId, $projectId, $ids, (string) $context->sub));

            return $this->pages->page($this->db->table('project_docs')->where('id', $docId)->first() ?? throw new ResourceNotFound, $role);
        });
    }

    /**
     * The people a stored page mentions (its JSON was cleaned when it was saved).
     *
     * @param  array<mixed>  $node
     * @return list<string>
     */
    private static function mentionsIn(array $node): array
    {
        $out = [];
        if (($node['type'] ?? null) === 'mention' && is_array($node['attrs'] ?? null) && is_string($node['attrs']['id'] ?? null)) {
            $out[] = $node['attrs']['id'];
        }
        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            if (is_array($child)) {
                $out = [...$out, ...self::mentionsIn($child)];
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  array<mixed>  $body
     * @return array<string, mixed>
     */
    private function write(WorkspaceContext $context, object $row, ProjectRole $role, string $title, array $body, string $event, bool $tell = false): array
    {
        $clean = RichText::clean($body, array_column($this->members->handle($context), 'sub'), true, $context->workspaceId, page: true);
        // M7.2 (c) review: twenty files a page — also when the references arrive with a save.
        if (count(DocFacts::filesIn($clean->document)) > self::MAX_FILES) {
            throw ValidationException::withMessages(['body' => 'errors.doc_files_limit']);
        }
        // H57 (4): only an edit tells, and only whoever the previous version did not mention yet — a
        // restored version or a copy is not someone writing a mention.
        $mentioned = $tell ? array_values(array_diff($clean->mentions, self::mentionsIn((array) json_decode((string) $row->body, true)))) : [];
        $next = (int) $row->version + 1;
        $this->db->table('project_docs')->where('id', $row->id)->update([
            'title' => $title, 'body' => json_encode($clean->document, JSON_THROW_ON_ERROR), 'body_text' => $clean->text,
            'version' => $next, 'updated_by' => $context->sub, 'updated_at' => now(),
        ]);
        $this->snapshot($context, (string) $row->id, $next, $title, $clean->document);
        $this->audit->record($event, $context->workspaceId, 'project_doc', (string) $row->id, ['version' => (int) $row->version], ['version' => $next], $context->sub);
        $this->outbox->record(new ProjectDocChanged('saved', (string) $context->workspaceId, (string) $row->project_id, [(string) $row->id], (string) $context->sub, mentions: $mentioned));

        return $this->pages->page($this->db->table('project_docs')->where('id', $row->id)->first() ?? throw new ResourceNotFound, $role);
    }

    /** One page copied (its current title and body) as a new page at v1, placed last under $parentId. */
    private function copy(WorkspaceContext $context, object $row, ?string $parentId, string $title): string
    {
        $id = (string) Str::ulid();
        $body = (array) json_decode((string) $row->body, true);
        $this->db->table('project_docs')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => (string) $row->project_id, 'parent_id' => $parentId,
            'title' => $title, 'body' => json_encode($body, JSON_THROW_ON_ERROR), 'body_text' => (string) $row->body_text,
            'position' => (int) $this->siblings((string) $row->project_id, $parentId)->max('position') + 1,
            'created_by' => $context->sub, 'updated_by' => $context->sub, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->snapshot($context, $id, 1, $title, $body);

        return $id;
    }

    /** @param  array<mixed>  $body  one version, and only the last 50 stay */
    private function snapshot(WorkspaceContext $context, string $docId, int $version, string $title, array $body): void
    {
        $this->db->table('project_doc_versions')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'doc_id' => $docId, 'version' => $version,
            'title' => $title, 'body' => json_encode($body, JSON_THROW_ON_ERROR), 'author_sub' => $context->sub, 'created_at' => now(),
        ]);
        $this->db->table('project_doc_versions')->where('doc_id', $docId)->where('version', '<=', $version - DocPages::VERSIONS)->delete();
    }

    private function writer(WorkspaceContext $context, string $projectId): ProjectRole
    {
        $role = $this->access->roleFor($context, $projectId) ?? throw new ResourceNotFound;
        if (! $role->canEditTasks()) {
            throw new Forbidden;
        }

        return $role;
    }

    /** A parent is a live top page of the same project — a subpage cannot have subpages. */
    private function parent(string $projectId, string $parentId): void
    {
        $parent = $this->db->table('project_docs')->where('id', $parentId)->where('project_id', $projectId)->whereNull('deleted_at')->first(['parent_id']);
        if ($parent === null || $parent->parent_id !== null) {
            throw ValidationException::withMessages(['parent_id' => 'errors.doc_too_deep']);
        }
    }

    /** @return Collection<int, \stdClass> */
    private function siblings(string $projectId, ?string $parentId): Collection
    {
        return $this->db->table('project_docs')->where('project_id', $projectId)->whereNull('deleted_at')
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->orderBy('position')->orderBy('id')->get(['id', 'position']);
    }

    /** @param  list<mixed>  $ids */
    private function renumber(array $ids): void
    {
        foreach (array_values($ids) as $i => $id) {
            $this->db->table('project_docs')->where('id', (string) $id)->update(['position' => $i]);
        }
    }
}
