<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * spec 18 (H33): carries out the erasures ventSSO asked for (EraseAccount queued them). Runs as the
 * owner role in the scheduler — the rows are in every workspace. Each module's listener commits on
 * its own, one after the other (no two sessions on the same rows: M5 review, the erasure lock).
 * A failed one stays pending and is tried again next minute; the stored name and address go when done.
 */
final class ErasePendingAccountsCommand extends Command
{
    protected $signature = 'accounts:erase-pending';

    protected $description = 'Erase, in every workspace, the accounts ventSSO deleted';

    public function handle(): int
    {
        $owner = DB::connection('pgsql_owner');
        foreach ($owner->table('account_erasures')->whereNull('done_at')->orderBy('requested_at')->limit(50)->get() as $row) {
            $sub = (string) $row->sub;
            try {
                event(new AccountErased($sub, $row->email === null ? null : (string) $row->email, $row->name === null ? null : (string) $row->name));
                $owner->table('account_erasures')->where('sub', $sub)->update(['done_at' => now(), 'email' => null, 'name' => null]);
                $this->line("erased: {$sub}");
            } catch (Throwable $e) {
                Log::error('account_erasure_failed', ['event' => 'account_erasure_failed', 'sub' => $sub, 'exception' => $e::class]);
            }
        }

        return self::SUCCESS;
    }
}
