<?php

declare(strict_types=1);

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Application\Actions\RekeyLongLists;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Projects\Domain\Events\ProjectChanged;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Weekly (and by hand): renumbers the ordered lists whose position keys grew past the threshold
 * (ADR-0004). Open boards of a renumbered project are told to read themselves again.
 */
final class RekeyPositionsCommand extends Command
{
    public const ACTOR = 'system:rekey';

    protected $signature = 'positions:rekey {--threshold= : renumber lists whose longest key is longer than this (default 200)}';

    protected $description = 'Renumber ordered lists whose position keys have grown too long';

    public function handle(RekeyLongLists $rekey, Outbox $outbox): int
    {
        $owner = DB::connection('pgsql_owner');
        $threshold = (int) ($this->option('threshold') ?? RekeyLongLists::THRESHOLD);
        $total = 0;
        foreach ((array) config('venttask.position_lists') as $list) {
            $done = $rekey->handle($owner, $list, $threshold);
            $total += count($done);
            $projects = array_values(array_unique(array_filter(array_map(fn (array $values): ?string => $values['project_id'] ?? null, $done))));
            if ($projects !== []) {
                $rows = $owner->table('projects')->whereIn('id', $projects)->get(['id', 'workspace_id']);
                DB::transaction(function () use ($outbox, $rows): void {
                    foreach ($rows as $row) {
                        $outbox->record(new ProjectChanged('rekeyed', trim((string) $row->workspace_id), trim((string) $row->id), self::ACTOR));
                    }
                });
            }
            if ($done !== []) {
                Log::info('positions.rekeyed', ['event' => 'positions.rekeyed', 'table' => $list['table'], 'lists' => count($done)]);
            }
            $this->line("{$list['table']}: ".count($done));
        }
        $this->line("lists renumbered: {$total}");

        return self::SUCCESS;
    }
}
