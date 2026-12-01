<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Application\Actions\CheckGoogleAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** M6.10 (Figma 161:26638): every 15 minutes, the workspaces still waiting for their Google admin. */
final class CheckGoogleAccessCommand extends Command
{
    protected $signature = 'integrations:check-google';

    protected $description = 'Confirm Google Drive for workspaces whose Google admin has let the app in';

    public function handle(CheckGoogleAccess $check): int
    {
        $this->line('confirmed '.$check->all(DB::connection('pgsql_owner')));

        return self::SUCCESS;
    }
}
