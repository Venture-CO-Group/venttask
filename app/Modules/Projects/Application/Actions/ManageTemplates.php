<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\InvalidRichText;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\RichText;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\Templates;
use App\Modules\Projects\Domain\DocTemplatePayload;
use App\Modules\Projects\Domain\Models\ProjectTemplate;
use App\Modules\Projects\Domain\TemplatePayload;
use App\Modules\Projects\Domain\TemplateRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.5 T6: renaming and deleting a template — the workspace's by its owners and admins, a personal
 * one by its owner. Deleting is undoable (rule 4): the row stays with deleted_at until the Undo.
 *
 * M6.10 (Figma 156:26037, dev notes 1–2 of 156:26360; extra 5): Duplicate — anyone who sees a
 * template copies it (a copy they could not manage in its scope becomes their own); Edit content —
 * a task template's title, description (allowlisted Tiptap), subtasks and relative due day, by
 * whoever manages it. Deleting never touches tasks made from it.
 */
final class ManageTemplates
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Templates $templates,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
        private readonly ProjectAccess $access,
    ) {}

    /** @param  array{name?: string, description?: string|null}  $changes */
    public function update(WorkspaceContext $context, string $id, array $changes): ProjectTemplate
    {
        return $this->db->transaction(function () use ($context, $id, $changes): ProjectTemplate {
            $template = $this->manageable($context, $id);
            if (isset($changes['name'])) {
                // M7.2: a doc template's name is 1–60 (Figma 167:26654 dev note 2).
                $template->name = mb_substr(trim($changes['name']), 0, $template->kind === 'doc' ? DocTemplatePayload::NAME_MAX : 120);
            }
            if (array_key_exists('description', $changes)) {
                $description = trim((string) $changes['description']);
                $template->description = $description === '' ? null : mb_substr($description, 0, 500);
            }
            $template->save();
            $this->audit->record('template.updated', $context->workspaceId, 'project_template', $template->id, null, ['name' => $template->name], $context->sub);

            return $template;
        });
    }

    public function delete(WorkspaceContext $context, string $id): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $id): IssuedUndo {
            $template = $this->manageable($context, $id);
            $template->forceFill(['deleted_at' => now(), 'deleted_by' => $context->sub])->save();
            $this->audit->record('template.deleted', $context->workspaceId, 'project_template', $template->id, ['name' => $template->name], null, $context->sub);

            return $this->undo->issue(RestoreTemplate::class, ['id' => $template->id]);
        });
    }

    public function restore(WorkspaceContext $context, string $id): void
    {
        $this->db->transaction(function () use ($context, $id): void {
            $template = $this->templates->find($context, $id, null, trashed: true);
            if (! $this->templates->canManage($context, $template)) {
                throw new Forbidden;
            }
            $template->forceFill(['deleted_at' => null, 'deleted_by' => null])->save();
            $this->audit->record('template.restored', $context->workspaceId, 'project_template', $template->id, null, ['name' => $template->name], $context->sub);
        });
    }

    public function duplicate(WorkspaceContext $context, string $id, string $name): ProjectTemplate
    {
        return $this->db->transaction(function () use ($context, $id, $name): ProjectTemplate {
            $source = $this->templates->find($context, $id);
            $keepScope = $this->templates->canManage($context, $source) || ($source->scope === 'project' && $this->access->roleFor($context, (string) $source->project_id)?->canEditTasks() === true);
            // M7.2 review: a doc template has no personal scope — whoever may not keep its scope does not copy it.
            if ($source->kind === 'doc' && ! $this->templates->canManage($context, $source)) {
                throw new Forbidden;
            }
            $copy = $source->replicate(['use_count', 'deleted_at', 'deleted_by']);
            $copy->forceFill([
                'name' => mb_substr(trim($name), 0, $source->kind === 'doc' ? DocTemplatePayload::NAME_MAX : 120),
                'owner_sub' => $context->sub,
                'scope' => $keepScope ? $source->scope : 'personal',
                'project_id' => $keepScope ? $source->project_id : null,
                'use_count' => 0,
            ])->save();
            $this->audit->record('template.duplicated', $context->workspaceId, 'project_template', $copy->id, null, ['from' => $source->id, 'scope' => $copy->scope], $context->sub);

            return $copy;
        });
    }

    /**
     * A task template's content for the editor: title, description, subtasks' titles, due day offset.
     *
     * @return array{title: string, description: array<string, mixed>|null, subtasks: list<array{title: string}>, due: int|null}
     */
    public function content(WorkspaceContext $context, string $id): array
    {
        $template = $this->templates->find($context, $id, 'task');
        $node = TemplatePayload::normalize('task', $template->payload, $context->workspaceId)['task'];

        return [
            'title' => (string) $node['title'],
            'description' => $node['description'],
            'subtasks' => array_map(fn (array $c): array => ['title' => (string) $c['title']], $node['subtasks']),
            'due' => $node['due'],
        ];
    }

    /**
     * M7.2 (b): a template's content for its editor or preview — a doc template's title and body
     * (the picker's live preview), a task template's draft.
     *
     * @return array<string, mixed>
     */
    public function contentFor(WorkspaceContext $context, string $id): array
    {
        $template = $this->templates->find($context, $id);

        return $template->kind === 'doc'
            ? DocTemplatePayload::content((array) $template->payload, $context->workspaceId)
            : $this->content($context, $id);
    }

    /**
     * @param  array{title: string, description?: array<string, mixed>|null, subtasks: list<array{title: string}>, due?: int|null}  $content
     */
    public function updateContent(WorkspaceContext $context, string $id, array $content): ProjectTemplate
    {
        return $this->db->transaction(function () use ($context, $id, $content): ProjectTemplate {
            $template = $this->templates->find($context, $id, 'task');
            if (! $this->templates->canManage($context, $template)) {
                throw new Forbidden;
            }
            if (isset($content['description'])) {
                try {
                    RichText::clean($content['description'], [], true, $context->workspaceId);
                } catch (InvalidRichText) {
                    throw TemplateRefused::invalid();
                }
            }
            $payload = $template->payload;
            $node = is_array($payload['task'] ?? null) ? $payload['task'] : [];
            $old = array_values(array_filter((array) ($node['subtasks'] ?? []), 'is_array'));
            // A kept subtask (same title) keeps what it had; a new one is just its title.
            $subtasks = [];
            foreach ($content['subtasks'] as $sub) {
                $title = trim((string) $sub['title']);
                $match = null;
                foreach ($old as $i => $o) {
                    if (($o['title'] ?? null) === $title) {
                        $match = $o;
                        unset($old[$i]);
                        break;
                    }
                }
                $subtasks[] = $match ?? ['title' => $title];
            }
            $node = [...$node, 'title' => trim($content['title']), 'subtasks' => $subtasks];
            if (array_key_exists('description', $content)) {
                $node['description'] = $content['description'];
            }
            if (array_key_exists('due', $content)) {
                $node['due'] = $content['due'];
            }
            $normalized = TemplatePayload::normalize('task', [...$payload, 'task' => $node], $context->workspaceId);
            $summary = TemplatePayload::summary('task', $normalized);
            $template->forceFill(['payload' => $normalized, 'subtask_count' => $summary['subtasks'], 'task_count' => $summary['tasks'], 'preview' => $summary['preview']])->save();
            $this->audit->record('template.content_edited', $context->workspaceId, 'project_template', $template->id, null, ['subtasks' => $summary['subtasks']], $context->sub);

            return $template;
        });
    }

    private function manageable(WorkspaceContext $context, string $id): ProjectTemplate
    {
        $template = $this->templates->find($context, $id);
        if (! $this->templates->canManage($context, $template)) {
            throw new Forbidden;
        }

        return $template;
    }
}
