<?php

declare(strict_types=1);

namespace App\Modules\Import\Console;

use App\Modules\Import\Application\Actions\AsanaConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Hourly: Asana tokens of drafts or ended runs left untouched for a day are forgotten (ADR-0010). */
final class ForgetImportTokensCommand extends Command
{
    protected $signature = 'imports:forget-tokens';

    protected $description = 'Forget the sealed Asana tokens of import drafts left alone for a day';

    public function handle(AsanaConnection $asana): int
    {
        $this->line('forgotten: '.$asana->forgetStale(DB::connection('pgsql_owner')));

        return self::SUCCESS;
    }
}
