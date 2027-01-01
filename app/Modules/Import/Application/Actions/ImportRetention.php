<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Actions;

use App\Modules\Files\Domain\Contracts\FileStorage;
use Illuminate\Database\ConnectionInterface;

/**
 * GDPR (spec 18): the uploaded sources hold names and addresses. They are kept only while the run
 * can still be undone (7 days) — then the files and their previews go; the run's log after 90 days
 * (spec 18: import log 90 days); a draft nobody touched for 30 days is removed with its files.
 */
final class ImportRetention
{
    public const LOG_DAYS = 90;

    public const DRAFT_DAYS = 30;

    public function __construct(private readonly FileStorage $storage) {}

    /** @return array{sources: int, logs: int, drafts: int} */
    public function prune(ConnectionInterface $owner): array
    {
        $sources = 0;
        $ended = $owner->table('import_runs')->whereIn('status', ['done', 'failed', 'cancelled', 'undone'])
            ->where(fn ($q) => $q->where('undo_until', '<', now())->orWhere(fn ($q) => $q->whereNull('undo_until')->where('updated_at', '<', now()->subDays(7))))
            ->pluck('id')->all();
        foreach (array_chunk($ended, 500) as $chunk) {
            foreach ($owner->table('import_sources')->whereIn('run_id', $chunk)->whereNull('pruned_at')->get(['id', 'file_key']) as $source) {
                $this->storage->delete((string) $source->file_key);
                $owner->table('import_sources')->where('id', $source->id)->update(['detection' => null, 'pruned_at' => now(), 'updated_at' => now()]); // the 20-row preview goes too
                $sources++;
            }
        }

        $logs = 0;
        foreach ($owner->table('import_runs')->whereNotNull('log_key')->where('finished_at', '<', now()->subDays(self::LOG_DAYS))->get(['id', 'log_key']) as $run) {
            $this->storage->delete((string) $run->log_key);
            $owner->table('import_runs')->where('id', $run->id)->update(['log_key' => null, 'updated_at' => now()]);
            $logs++;
        }

        $drafts = 0;
        foreach ($owner->table('import_runs')->where('status', 'draft')->where('updated_at', '<', now()->subDays(self::DRAFT_DAYS))->pluck('id') as $runId) {
            foreach ($owner->table('import_sources')->where('run_id', $runId)->pluck('file_key') as $key) {
                $this->storage->delete((string) $key);
            }
            $owner->table('import_runs')->where('id', $runId)->delete();
            $drafts++;
        }

        return ['sources' => $sources, 'logs' => $logs, 'drafts' => $drafts];
    }
}
