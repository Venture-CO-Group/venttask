<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Fields\Application\Queries\TaskExtras;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Application\Queries\ProjectSections;
use App\Modules\Tasks\Domain\FormQuestions;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;

/**
 * M6.6 E3: a project's forms as their editor shows them (Figma 145:23561) — only to who may manage
 * them (owner, admin, project admin): the public link is part of it.
 */
final class FormEditor
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectAccess $projects,
        private readonly ProjectSections $sections,
        private readonly TaskExtras $fields,
    ) {}

    /** @return array{data: list<array<string, mixed>>, meta: array<string, mixed>} */
    public function list(WorkspaceContext $context, string $projectId): array
    {
        $this->requireManager($context, $projectId);
        $rows = $this->db->table('forms')->where('project_id', $projectId)->whereNull('deleted_at')->orderBy('created_at')->orderBy('id')->limit(100)->get();
        $counts = $this->responses($rows->pluck('id')->map(fn ($id): string => (string) $id)->all());

        return [
            'data' => $rows->map(fn (object $f): array => $this->view($f, $counts[trim((string) $f->id)] ?? 0))->all(),
            'meta' => [
                'sections' => array_map(fn (array $s): array => ['id' => $s['id'], 'name' => $s['name']], $this->sections->ofProject($projectId)),
                'fields' => array_values(array_map(
                    fn (array $f): array => ['id' => $f['id'], 'name' => $f['name'], 'type' => $f['type'], 'options' => $f['options']],
                    array_filter($this->fields->fieldsOf($projectId), fn (array $f): bool => in_array($f['type'], FormQuestions::FIELD_TYPES, true)),
                )),
                'limits' => ['max_files' => (int) config('venttask.forms.max_files'), 'file_max_mb' => (int) config('venttask.forms.file_max_mb'), 'per_ip_hour' => (int) config('venttask.forms.per_ip_hour')],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function one(WorkspaceContext $context, string $formId): array
    {
        $form = $this->db->table('forms')->where('id', $formId)->whereNull('deleted_at')->first();
        if ($form === null) {
            throw new ResourceNotFound;
        }
        $this->requireManager($context, (string) $form->project_id);

        return $this->view($form, $this->responses([$formId])[$formId] ?? 0);
    }

    /** @return array<string, mixed> */
    private function view(object $f, int $responses): array
    {
        try {
            $url = rtrim((string) config('app.url'), '/').'/f/'.Crypt::decryptString((string) $f->token_encrypted);
        } catch (DecryptException) {
            $url = null; // APP_KEY rotated: the link still works by hash, but only a new one can be shown
        }

        return [
            'id' => trim((string) $f->id),
            'project_id' => trim((string) $f->project_id),
            'name' => (string) $f->name,
            'intro' => (string) ($f->intro ?? ''),
            'questions' => array_map(fn (array $q): array => FormQuestions::read($q), (array) json_decode((string) $f->questions, true)),
            'section_id' => $f->section_id === null ? null : trim((string) $f->section_id),
            'assignee_sub' => $f->assignee_sub,
            'allow_files' => (bool) $f->allow_files,
            'notify_followers' => (bool) $f->notify_followers,
            'send_receipt' => (bool) $f->send_receipt,
            'enabled' => (bool) $f->enabled,
            'url' => $url,
            'responses' => $responses,
            'version' => (int) $f->version,
            'receipts_available' => (bool) config('venttask.forms.receipt_enabled'),
        ];
    }

    /**
     * @param  list<string>  $formIds
     * @return array<string, int>
     */
    private function responses(array $formIds): array
    {
        if ($formIds === []) {
            return [];
        }

        return $this->db->table('form_submissions')->whereIn('form_id', $formIds)->groupBy('form_id')->selectRaw('form_id, count(*) as c')->get()
            ->mapWithKeys(fn (object $r): array => [trim((string) $r->form_id) => (int) $r->c])->all();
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
}
