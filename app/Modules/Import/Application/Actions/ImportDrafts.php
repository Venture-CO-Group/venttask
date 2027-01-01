<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\FileRefused;
use App\Modules\Files\Domain\PresignedUpload;
use App\Modules\Import\Domain\Contracts\ChoosesColumns;
use App\Modules\Import\Domain\Contracts\Importer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\Model\Source;
use App\Modules\Import\Infrastructure\Readers\Formats;
use App\Modules\Import\Infrastructure\Readers\TextFile;
use App\Modules\Import\Infrastructure\Readers\XlsxSheet;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Wizard steps 1–2 (spec 11.2, Figma 118:7908, 118:8270): an import holds up to 50 files, one
 * project each. Every file goes straight to the storage on a presigned URL (rule 9), then it is
 * recognised — format, encoding, delimiter, rows, a 20-row preview, what it holds. The draft stays
 * when the wizard is left (uiux 5.10). Owners and admins only (spec 5.3).
 */
final class ImportDrafts
{
    public const MAX_FILES = 50;

    private const MIME = ['json' => 'application/json', 'csv' => 'text/csv', 'tsv' => 'text/tab-separated-values', 'txt' => 'text/plain',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly FileStorage $storage,
        private readonly AuditLog $audit,
    ) {}

    public function create(WorkspaceContext $context): string
    {
        self::requireImporter($context);
        $id = (string) Str::ulid();
        $this->db->table('import_runs')->insert(['id' => $id, 'workspace_id' => $context->workspaceId, 'created_by' => $context->sub, 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('import.created', $context->workspaceId, 'import_run', $id, null, null, $context->sub);

        return $id;
    }

    /** @return array{0: string, 1: PresignedUpload} */
    public function addFile(WorkspaceContext $context, string $runId, string $name, int $bytes): array
    {
        // No file store yet (H3): the upload / archive has nowhere to go — said plainly.
        if (config('venttask.drivers.file_storage') === 'off') {
            throw FileRefused::unavailable();
        }
        $this->draft($context, $runId);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! isset(self::MIME[$extension])) {
            throw ImportRefused::unreadable();
        }
        if ($bytes > TextFile::MAX_BYTES) {
            throw ImportRefused::tooLarge();
        }
        if ($extension === 'xlsx' && $bytes > XlsxSheet::MAX_BYTES) {
            throw ImportRefused::sheetTooLarge();
        }

        return $this->db->transaction(function () use ($context, $runId, $name, $bytes, $extension): array {
            $this->db->table('import_runs')->where('id', $runId)->lockForUpdate()->first();
            $count = $this->db->table('import_sources')->where('run_id', $runId)->count();
            if ($count >= self::MAX_FILES) {
                throw ImportRefused::tooManyFiles();
            }
            $id = (string) Str::ulid();
            $key = "{$context->workspaceId}/imports/{$runId}/{$id}";
            $this->db->table('import_sources')->insert([
                'id' => $id, 'workspace_id' => $context->workspaceId, 'run_id' => $runId, 'position' => $count, 'status' => 'uploading',
                'file_name' => mb_substr($name, 0, 255), 'file_key' => $key, 'file_bytes' => $bytes, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$id, $this->storage->presignUpload($key, self::MIME[$extension], $bytes)];
        });
    }

    /** The upload has arrived: recognise it (or mark it unreadable, with why). Calling it again recognises it again. */
    public function uploaded(WorkspaceContext $context, string $runId, string $sourceId): void
    {
        $file = $this->file($context, $runId, $sourceId);
        $stat = $this->storage->stat((string) $file->file_key);
        if ($stat === null || $stat['bytes'] !== (int) $file->file_bytes) {
            throw ValidationException::withMessages(['file' => 'errors.import_not_arrived']);
        }
        $this->recognise($context, $runId, $sourceId);
    }

    /** What the stored source is: its format, a preview and counts — or unreadable, with why. */
    public function recognise(WorkspaceContext $context, string $runId, string $sourceId): void
    {
        $file = $this->db->table('import_sources')->where('id', $sourceId)->where('run_id', $runId)->first() ?? throw new ResourceNotFound;
        $source = new Source((string) $file->file_name, $this->storage->get((string) $file->file_key), ($file->external_id ?? null) !== null);

        try {
            $importer = Formats::for($source);
            $detection = $importer->detect($source);
            $columns = $importer instanceof ChoosesColumns ? $importer->guessColumns($source) : [];
            $this->db->table('import_sources')->where('id', $sourceId)->update([
                'status' => 'ready', 'format' => $importer->format(), 'error_code' => null,
                'detection' => json_encode([...(array) $detection, 'preview' => $importer->preview($source)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'columns' => json_encode($columns, JSON_THROW_ON_ERROR),
                'counts' => json_encode($this->counts($importer, $source, $columns), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        } catch (ImportRefused $e) {
            // Not an error of the request: the file stays in the list, marked, with the reason (Figma 118:7908).
            $this->db->table('import_sources')->where('id', $sourceId)->update(['status' => 'unreadable', 'error_code' => $e->errorCode(), 'updated_at' => now()]);

            return;
        }
        $this->audit->record('import.file_added', $context->workspaceId, 'import_run', $runId, null, ['format' => $importer->format(), 'bytes' => (int) $file->file_bytes], $context->sub);
    }

    /**
     * A generic CSV or a monday.com board: which column is what (role → column), which columns to
     * leave out, and — for a board — which label of its status column means done.
     *
     * @param  array<string, string>  $columns
     * @param  list<string>  $skip
     */
    public function columns(WorkspaceContext $context, string $runId, string $sourceId, array $columns, array $skip): void
    {
        $file = $this->file($context, $runId, $sourceId);
        $importer = $file->format === null ? null : Formats::named((string) $file->format);
        if (! $importer instanceof ChoosesColumns) {
            throw new ResourceNotFound;
        }
        if (array_diff_key($columns, array_flip($importer::roles())) !== []) {
            throw ValidationException::withMessages(['columns' => 'errors.import_column_unknown']);
        }
        $detection = (array) json_decode((string) $file->detection, true);
        $known = (array) ($detection['columns'] ?? []);
        // "done" names a label, not a column: one of the chosen status column's.
        if (isset($columns['done']) && ! in_array($columns['done'], (array) ($detection['labels'][$columns['status'] ?? ''] ?? []), true)) {
            throw ValidationException::withMessages(['columns' => 'errors.import_column_unknown']);
        }
        foreach ([...array_values(array_diff_key($columns, ['done' => true])), ...$skip] as $column) {
            if (! in_array($column, $known, true)) {
                throw ValidationException::withMessages(['columns' => 'errors.import_column_unknown']);
            }
        }
        $columns = $columns + ($skip === [] ? [] : ['skip' => implode(',', $skip)]);
        $source = new Source((string) $file->file_name, $this->storage->get((string) $file->file_key), ($file->external_id ?? null) !== null);
        $this->db->table('import_sources')->where('id', $sourceId)->update([
            'columns' => json_encode($columns, JSON_THROW_ON_ERROR),
            'counts' => json_encode($this->counts($importer, $source, $columns), JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    public function removeFile(WorkspaceContext $context, string $runId, string $sourceId): void
    {
        $file = $this->file($context, $runId, $sourceId);
        $this->db->table('import_sources')->where('id', $sourceId)->delete();
        $this->storage->delete((string) $file->file_key);
    }

    /** Discarding a draft (rule 4: confirmed in the UI) removes its uploaded files too. */
    public function discard(WorkspaceContext $context, string $runId): void
    {
        $this->draft($context, $runId);
        $keys = $this->db->table('import_sources')->where('run_id', $runId)->pluck('file_key')->all();
        $this->db->table('import_runs')->where('id', $runId)->delete(); // the sealed token goes with the row
        foreach ($keys as $key) {
            $this->storage->delete((string) $key);
        }
        $this->audit->record('import.discarded', $context->workspaceId, 'import_run', $runId, ['files' => count($keys)], null, $context->sub);
    }

    public static function requireImporter(WorkspaceContext $context): void
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new Forbidden;
        }
    }

    private function draft(WorkspaceContext $context, string $runId): object
    {
        self::requireImporter($context);
        $run = $this->db->table('import_runs')->where('id', $runId)->first() ?? throw new ResourceNotFound;
        if ($run->status !== 'draft') {
            throw ValidationException::withMessages(['run' => 'errors.import_not_draft']);
        }

        return $run;
    }

    private function file(WorkspaceContext $context, string $runId, string $sourceId): object
    {
        $this->draft($context, $runId);

        return $this->db->table('import_sources')->where('id', $sourceId)->where('run_id', $runId)->first() ?? throw new ResourceNotFound;
    }

    /**
     * What the source holds; for a generic CSV without a title column yet, nothing.
     *
     * @param  array<string, string>  $columns
     * @return array<string, int>|null
     */
    private function counts(Importer $importer, Source $source, array $columns): ?array
    {
        if ($importer->format() === 'generic_csv' && ! isset($columns['title'])) {
            return null;
        }

        try {
            return $importer->read($source, $columns)->counts();
        } catch (ImportRefused $e) {
            if ($e->errorCode() === 'import_no_title') {
                return null;
            }

            throw $e;
        }
    }
}
