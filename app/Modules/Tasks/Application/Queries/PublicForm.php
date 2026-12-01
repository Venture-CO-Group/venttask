<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Fields\Application\Queries\TaskExtras;
use App\Modules\Tasks\Application\Actions\ManageForms;
use App\Modules\Tasks\Domain\FormQuestions;
use App\Modules\Tasks\Domain\FormRefused;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.6 E3: a public form found by its link's token — outside every workspace. The owner-role
 * function venttask_form_for_token() answers for the exact hash only and returns just the form's
 * and workspace's ids (and whether it is paused); everything else is read inside that one
 * workspace's scope as the form's own system actor. An unknown, rotated or deleted token is the
 * same 404 (FormRefused::notFound), whatever the reason.
 */
final class PublicForm
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly TaskExtras $fields,
    ) {}

    /** @return array{form_id: string, workspace_id: string, enabled: bool} */
    public function resolve(string $token): array
    {
        // Shape first: anything but a 43-character base64url token is not looked up (same 404).
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            throw FormRefused::notFound();
        }
        $row = $this->db->selectOne('select form_id, workspace_id, enabled from venttask_form_for_token(?)', [hash('sha256', $token)]);
        if ($row === null) {
            throw FormRefused::notFound();
        }

        return ['form_id' => trim((string) $row->form_id), 'workspace_id' => trim((string) $row->workspace_id), 'enabled' => (bool) $row->enabled];
    }

    public static function context(string $formId, string $workspaceId): WorkspaceContext
    {
        return WorkspaceContext::scoped(ManageForms::ACTOR_PREFIX.$formId, $workspaceId, 'owner');
    }

    /**
     * What the public page shows: the form's own words, the workspace and project names (the header,
     * Figma 145:24047), and for a custom-field question its options. Nothing about the workspace's
     * people, tasks or other projects.
     *
     * @param  array{form_id: string, workspace_id: string, enabled: bool}  $found
     * @return array{id: string, name: string, intro: string, workspace: string, project: string, archived: bool, allow_files: bool, questions: list<array<string, mixed>>}
     */
    public function page(array $found): array
    {
        return $this->scope->run(self::context($found['form_id'], $found['workspace_id']), function () use ($found): array {
            $form = $this->db->table('forms as f')->join('projects as p', 'p.id', '=', 'f.project_id')->join('workspaces as w', 'w.id', '=', 'f.workspace_id')
                ->where('f.id', $found['form_id'])->first(['f.name', 'f.intro', 'f.questions', 'f.allow_files', 'f.project_id', 'p.name as project', 'p.archived_at', 'w.name as workspace']);
            if ($form === null) {
                throw FormRefused::notFound();
            }
            $fields = [];
            foreach ($this->fields->fieldsOf(trim((string) $form->project_id)) as $field) {
                $fields[(string) $field['id']] = $field;
            }
            $questions = [];
            foreach ((array) json_decode((string) $form->questions, true) as $q) {
                if (! is_array($q)) {
                    continue;
                }
                $q = FormQuestions::read($q);
                $field = $q['target'] === 'field' ? ($fields[(string) $q['field_id']] ?? null) : null;
                if ($q['target'] === 'field' && $field === null) {
                    continue; // the field was deleted since: the question goes quietly
                }
                $questions[] = [
                    'key' => (string) $q['key'], 'label' => (string) $q['label'], 'help' => (string) ($q['help'] ?? ''), 'required' => (bool) $q['required'],
                    'target' => (string) $q['target'],
                    'kind' => $field === null ? match ($q['target']) {
                        'email' => 'email', 'due' => 'date', 'description' => 'textarea',
                        'text' => match ($q['kind']) {
                            'short' => 'text', 'single' => 'select', 'multi' => 'multi_select', default => 'textarea'
                        },
                        default => 'text',
                    } : (string) $field['type'],
                    'field_id' => $field['id'] ?? null,
                    'options' => array_map(fn (array $o): array => ['id' => (string) $o['id'], 'name' => (string) $o['name']], $field === null ? $q['options'] : (array) $field['options']),
                ];
            }

            return [
                // The page's time stamp is bound to it (SubmitForm::stamp); never shown.
                'id' => (string) $found['form_id'],
                'name' => (string) $form->name, 'intro' => (string) ($form->intro ?? ''),
                'workspace' => (string) $form->workspace, 'project' => (string) $form->project,
                'archived' => $form->archived_at !== null, 'allow_files' => (bool) $form->allow_files,
                'questions' => $questions,
            ];
        });
    }
}
