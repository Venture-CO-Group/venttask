<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tasks\Application\Queries\TaskAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;

/** The files of a task, as the panel lists them (spec 9). */
final class TaskFiles
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskAccess $tasks,
        private readonly ProfileNames $names,
    ) {}

    /** @return list<array<string, mixed>> */
    public function handle(WorkspaceContext $context, string $taskId): array
    {
        $role = $this->tasks->roleForId($context, $taskId) ?? throw new ResourceNotFound;
        $rows = $this->db->table('files')->where('task_id', $taskId)->where('upload_status', 'complete')->whereNull('deleted_at')
            ->orderBy('created_at')->orderBy('id')->limit(500)->get();
        $people = $this->names->of($rows->pluck('uploaded_by')->map(fn ($s): string => (string) $s)->all());

        return $rows->map(fn (object $f): array => self::view($f, $people[(string) $f->uploaded_by] ?? '', $context->sub === $f->uploaded_by || $role->canEditTasks()))->all();
    }

    /** @return array<string, mixed> */
    public static function view(object $f, string $uploader, bool $canRemove): array
    {
        $status = ScanStatus::from((string) $f->scan_status);

        return [
            'id' => (string) $f->id,
            'name' => (string) $f->name,
            'mime' => (string) $f->mime,
            'bytes' => (int) $f->bytes,
            'scan_status' => $status->value,
            'uploaded_by' => ['sub' => (string) $f->uploaded_by, 'name' => $uploader],
            'created_at' => (new \DateTimeImmutable((string) $f->created_at))->format(DATE_ATOM),
            // M6.6 E3: a file from a public form ("form") opens only when clean (rule 9) — M6.10: a post's file too.
            'origin' => in_array($f->origin ?? null, ['form', 'email'], true) ? (string) $f->origin : null,
            'can' => ['download' => $status->allowsDownload() && $f->upload_status === 'complete' && ((($f->origin ?? null) === null && ($f->post_id ?? null) === null) || $status === ScanStatus::Clean), 'preview' => $status->allowsPreview() && $f->thumbnail_key !== null, 'remove' => $canRemove],
        ];
    }

    /**
     * Who uploaded a file and under which name — for telling them about it (inside the scope).
     *
     * @return array{name: string, uploaded_by: string, task_id: string}|null
     */
    public function facts(string $fileId): ?array
    {
        $row = $this->db->table('files')->where('id', $fileId)->first(['name', 'uploaded_by', 'task_id']);

        return $row === null ? null : ['name' => (string) $row->name, 'uploaded_by' => (string) $row->uploaded_by, 'task_id' => trim((string) $row->task_id)];
    }

    /**
     * M6.6 E4: a live file as proofing needs it — its task, name, and whether it is a clean image
     * with a preview (pins only there, rule 9). Inside the scope; visibility is the caller's check.
     *
     * @return array{task_id: string, name: string, proofable: bool}|null
     */
    public function image(string $fileId): ?array
    {
        // A post's file (M6.10) is never proofed: only a task's.
        $row = $this->db->table('files')->where('id', $fileId)->whereNotNull('task_id')->whereNull('deleted_at')->where('upload_status', 'complete')->first(['task_id', 'name', 'mime', 'scan_status', 'thumbnail_key']);

        return $row === null ? null : [
            'task_id' => trim((string) $row->task_id), 'name' => (string) $row->name,
            'proofable' => $row->scan_status === 'clean' && $row->thumbnail_key !== null && in_array($row->mime, (array) config('venttask.files.thumbnail_types'), true),
        ];
    }
}
