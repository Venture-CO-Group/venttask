<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Fields\Application\Queries\TaskExtras;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Application\Queries\FormEditor;
use App\Modules\Tasks\Domain\FormQuestions;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M6.6 E3 (Figma 145:23561 + dev notes 1–2): a project's public forms. Owner, admin and project
 * admin create, edit (If-Match), pause, regenerate the link (the old one is gone at once) and delete
 * (Undo). Changes apply to new responses only. The link's token is shown to managers only; stored as
 * its hash (lookup) and APP_KEY-encrypted (so the editor can copy it again), never in clear.
 */
final class ManageForms
{
    /** A form acts as its own system actor ("system:form:{id}"): never a person, never notified. */
    public const ACTOR_PREFIX = 'system:form:';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly ProjectSections $sections,
        private readonly TaskExtras $fields,
        private readonly CreateTask $tasks,
        private readonly FormEditor $editor,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
        private readonly Messages $messages,
    ) {}

    /** @return array<string, mixed> the new form as the editor shows it */
    public function create(WorkspaceContext $context, string $projectId, string $name, string $locale): array
    {
        $this->requireManager($context, $projectId);

        return $this->db->transaction(function () use ($context, $projectId, $name, $locale): array {
            $id = (string) Str::ulid();
            [$hash, $sealed] = self::newToken();
            $label = fn (string $key): string => $this->messages->text($locale, "publicform.defaults.{$key}");
            $this->db->table('forms')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId, 'name' => $name,
                'questions' => json_encode(FormQuestions::defaults($label), JSON_THROW_ON_ERROR),
                'token_hash' => $hash, 'token_encrypted' => $sealed, 'created_by' => $context->sub,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('form.created', $context->workspaceId, 'form', $id, null, ['project_id' => $projectId], $context->sub);

            return $this->editor->one($context, $id);
        });
    }

    /**
     * @param  array<string, mixed>  $changes  validated FormSettingsRequest fields
     * @return array<string, mixed>
     */
    public function update(WorkspaceContext $context, string $formId, int $version, array $changes): array
    {
        return $this->db->transaction(function () use ($context, $formId, $version, $changes): array {
            $form = $this->find($context, $formId);
            if ((int) $form->version !== $version) {
                throw new VersionConflict($this->editor->one($context, $formId), (int) $form->version);
            }
            $row = [];
            foreach (['name', 'intro', 'allow_files', 'notify_followers', 'send_receipt', 'enabled'] as $key) {
                if (array_key_exists($key, $changes)) {
                    $row[$key] = in_array($key, ['name', 'intro'], true) ? $changes[$key] : (bool) $changes[$key];
                }
            }
            if (array_key_exists('questions', $changes)) {
                $fields = [];
                foreach ($this->fields->fieldsOf((string) $form->project_id) as $field) {
                    $fields[(string) $field['id']] = ['type' => (string) $field['type'], 'options' => (array) $field['options']];
                }
                $row['questions'] = json_encode(FormQuestions::normalize($changes['questions'], $fields), JSON_THROW_ON_ERROR);
            }
            if (array_key_exists('section_id', $changes)) {
                $section = $changes['section_id'] === null ? null : $this->sections->find((string) $changes['section_id']);
                if ($changes['section_id'] !== null && ($section === null || $section['project_id'] !== trim((string) $form->project_id))) {
                    throw ValidationException::withMessages(['section_id' => ['form_section_invalid']]);
                }
                $row['section_id'] = $section['id'] ?? null;
            }
            if (array_key_exists('assignee_sub', $changes)) {
                // A member who sees the project (the same rule as assigning a task by hand).
                $this->tasks->checkAssignee($context, $changes['assignee_sub'], [trim((string) $form->project_id)]);
                $row['assignee_sub'] = $changes['assignee_sub'];
            }
            $this->db->table('forms')->where('id', $formId)->update([...$row, 'version' => $version + 1, 'updated_at' => now()]);
            $this->audit->record('form.updated', $context->workspaceId, 'form', $formId, null, ['fields' => array_keys($row)], $context->sub);

            return $this->editor->one($context, $formId);
        });
    }

    /**
     * M6.10 extra 9 (Figma 159:26237): a copy of a form — its words, questions and settings, under
     * a new name and a new public link; none of the old form's responses come along.
     *
     * @return array<string, mixed>
     */
    public function duplicate(WorkspaceContext $context, string $formId, string $name): array
    {
        return $this->db->transaction(function () use ($context, $formId, $name): array {
            $form = $this->find($context, $formId);
            $id = (string) Str::ulid();
            [$hash, $sealed] = self::newToken();
            $this->db->table('forms')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $form->project_id,
                'section_id' => $form->section_id, 'assignee_sub' => $form->assignee_sub, 'name' => $name,
                'intro' => $form->intro, 'questions' => $form->questions, 'allow_files' => $form->allow_files,
                'notify_followers' => $form->notify_followers, 'send_receipt' => $form->send_receipt, 'enabled' => $form->enabled,
                'token_hash' => $hash, 'token_encrypted' => $sealed, 'created_by' => $context->sub,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('form.duplicated', $context->workspaceId, 'form', $id, null, ['from' => $formId], $context->sub);

            return $this->editor->one($context, $id);
        });
    }

    /**
     * A new public link: the old one answers 404 from this moment (dev note 2).
     *
     * @return array<string, mixed>
     */
    public function regenerate(WorkspaceContext $context, string $formId): array
    {
        return $this->db->transaction(function () use ($context, $formId): array {
            $form = $this->find($context, $formId);
            [$hash, $sealed] = self::newToken();
            $this->db->table('forms')->where('id', $formId)->update(['token_hash' => $hash, 'token_encrypted' => $sealed, 'version' => (int) $form->version + 1, 'updated_at' => now()]);
            $this->audit->record('form.link_regenerated', $context->workspaceId, 'form', $formId, null, null, $context->sub);

            return $this->editor->one($context, $formId);
        });
    }

    public function delete(WorkspaceContext $context, string $formId): IssuedUndo
    {
        return $this->db->transaction(function () use ($context, $formId): IssuedUndo {
            $this->find($context, $formId);
            $this->db->table('forms')->where('id', $formId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'updated_at' => now()]);
            $this->audit->record('form.deleted', $context->workspaceId, 'form', $formId, null, null, $context->sub);

            return $this->undo->issue(RestoreForm::class, ['form_id' => $formId]);
        });
    }

    public function restore(WorkspaceContext $context, string $formId): void
    {
        $this->db->transaction(function () use ($context, $formId): void {
            $form = $this->db->table('forms')->where('id', $formId)->whereNotNull('deleted_at')->lockForUpdate()->first();
            if ($form === null) {
                return;
            }
            $this->requireManager($context, (string) $form->project_id);
            $this->db->table('forms')->where('id', $formId)->update(['deleted_at' => null, 'deleted_by' => null, 'updated_at' => now()]);
            $this->audit->record('form.restored', $context->workspaceId, 'form', $formId, null, null, $context->sub);
        });
    }

    /** A live form of a project the person manages: 404 when they cannot see the project, 403 when they only see it. */
    private function find(WorkspaceContext $context, string $formId): object
    {
        $form = $this->db->table('forms')->where('id', $formId)->whereNull('deleted_at')->lockForUpdate()->first();
        if ($form === null) {
            throw new ResourceNotFound;
        }
        $this->requireManager($context, (string) $form->project_id);

        return $form;
    }

    private function requireManager(WorkspaceContext $context, string $projectId): void
    {
        $role = $this->projects->roleFor($context, $projectId);
        if ($role === null) {
            throw new ResourceNotFound;
        }
        if (! $role->canManage()) {
            throw new Forbidden;
        }
    }

    /** @return array{0: string, 1: string} the token's hash and its sealed form (the token itself is never kept) */
    private static function newToken(): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [hash('sha256', $token), Crypt::encryptString($token)];
    }
}
