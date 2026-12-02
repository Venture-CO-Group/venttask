<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console;

use App\Modules\Accounts\Application\Actions\ReconcileAccounts;
use Illuminate\Console\Command;

/**
 * M6.13 (H19): nightly, the accounts ventSSO no longer has are erased as if the `user.deleted`
 * webhook had arrived — with the brakes in ReconcileAccounts (canary, two-phase, ratio, breaker,
 * ceiling). The Null check (VENTSSO_RECONCILE_LIVE=false) answers nothing: the canary fails and
 * nothing happens until a human switches the flag on (HUMAN-QUEUE H70).
 */
final class ReconcileAccountsCommand extends Command
{
    protected $signature = 'accounts:reconcile {--max-checks=5000 : profiles asked per run} {--max-seconds=1800 : time budget per run}';

    protected $description = 'Erase the accounts ventSSO no longer knows (a missed user.deleted webhook)';

    public function handle(ReconcileAccounts $reconcile): int
    {
        if (! config('venttask.live_flags.ventsso_reconcile')) {
            $this->line('off (VENTSSO_RECONCILE_LIVE=false)');

            return self::SUCCESS;
        }
        $out = $reconcile->handle(max(1, (int) $this->option('max-checks')), max(1, (int) $this->option('max-seconds')));
        if ($out['status'] === 'aborted') {
            $this->error("aborted: {$out['reason']} (checked {$out['checked']})");

            return self::FAILURE;
        }
        $this->line("checked: {$out['checked']}, suspected: {$out['suspected']}, erased: {$out['erased']}");

        return self::SUCCESS;
    }
}
