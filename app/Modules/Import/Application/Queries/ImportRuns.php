<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\ResourceNotFound;
use Illuminate\Database\ConnectionInterface;

/** The import history (Settings · Import & export) and one import as the wizard shows it. */
final class ImportRuns
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
    ) {}

    /** @return list<array<string, mixed>> newest first, without previews; with the starter's name (the history, Figma 118:9968) */
    public function recent(int $limit = 50): array
    {
        $runs = $this->db->table('import_runs')->orderByDesc('created_at')->limit($limit)->get();
        $files = $this->db->table('import_sources')->whereIn('run_id', $runs->pluck('id')->all())->orderBy('position')->get()->groupBy('run_id');
        $names = $this->names->of($runs->pluck('created_by')->unique()->map(fn ($s): string => (string) $s)->values()->all());

        return $runs->map(fn (object $run): array => [...$this->shape($run, ($files[$run->id] ?? collect())->all(), withPreview: false), 'created_by_name' => $names[(string) $run->created_by] ?? ''])->values()->all();
    }

    /** @return array<string, mixed> */
    public function one(string $runId): array
    {
        $run = $this->db->table('import_runs')->where('id', $runId)->first() ?? throw new ResourceNotFound;

        return $this->shape($run, $this->db->table('import_sources')->where('run_id', $runId)->orderBy('position')->get()->all(), withPreview: true);
    }

    public function logKey(string $runId): ?string
    {
        $key = $this->db->table('import_runs')->where('id', $runId)->value('log_key');

        return is_string($key) ? $key : null;
    }

    /**
     * @param  list<object>  $files
     * @return array<string, mixed>
     */
    private function shape(object $run, array $files, bool $withPreview): array
    {
        return [
            'id' => (string) $run->id,
            'status' => (string) $run->status,
            'source' => (string) $run->source,
            'report' => json_decode((string) ($run->report ?? 'null'), true),
            'progress' => json_decode((string) ($run->progress ?? 'null'), true),
            'cancel_requested' => $run->cancel_requested_at !== null,
            'has_log' => $run->log_key !== null,
            'error_code' => $run->error_code,
            'created_by' => (string) $run->created_by,
            'created_at' => (string) $run->created_at,
            'finished_at' => $run->finished_at,
            'undo_until' => $run->undo_until,
            'files' => array_map(function (object $file) use ($withPreview): array {
                $detection = json_decode((string) ($file->detection ?? 'null'), true);
                if (is_array($detection) && ! $withPreview) {
                    unset($detection['preview']);
                }

                return [
                    'id' => (string) $file->id,
                    'status' => (string) $file->status,
                    'name' => (string) $file->file_name,
                    'bytes' => (int) $file->file_bytes,
                    'format' => $file->format,
                    'detection' => $detection,
                    'columns' => json_decode((string) ($file->columns ?? 'null'), true),
                    'counts' => json_decode((string) ($file->counts ?? 'null'), true),
                    'error_code' => $file->error_code,
                    'project_id' => $file->project_id === null ? null : trim((string) $file->project_id),
                ];
            }, $files),
        ];
    }
}
