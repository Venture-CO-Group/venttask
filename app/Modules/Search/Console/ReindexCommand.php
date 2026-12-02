<?php

declare(strict_types=1);

namespace App\Modules\Search\Console;

use App\Modules\Search\Application\Actions\IndexDocuments;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Sets the indexes up and writes every workspace's tasks and projects again (idempotent). */
final class ReindexCommand extends Command
{
    protected $signature = 'search:reindex {--workspace= : only this workspace id}';

    protected $description = 'Configure the Meilisearch indexes and re-index tasks and projects';

    public function handle(SearchIndex $index, IndexDocuments $documents): int
    {
        $index->configure();
        // M6.12: never a deleted workspace (its documents are out of the engine until a restore).
        $ids = DB::connection('pgsql_owner')->table('workspaces')->whereNull('deleted_at')
            ->when($this->option('workspace'), fn ($q, $id) => $q->where('id', $id))->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $this->line("{$id}: ".$documents->workspace(trim((string) $id)));
        }

        return self::SUCCESS;
    }
}
