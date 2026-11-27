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
            'can' => ['download' => $status->allowsDownload() && $f->upload_status === 'complete', 'preview' => $status->allowsPreview() && $f->thumbnail_key !== null, 'remove' => $canRemove],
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
}
