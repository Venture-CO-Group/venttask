<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * spec 18 (H33): the account is gone from ventSSO. Its name and address leave ventTask now; the
 * row stays (tasks and comments point at it and show "Deleted user"), and every module forgets
 * what was only this person's (AccountErased). Personal settings go too. Idempotent.
 */
final class EraseAccount
{
    public function __construct(private readonly AuditLog $audit) {}

    public function handle(string $sub): void
    {
        // The account-level audit line (and, through it, ventSec's account.erased event — M5.7).
        DB::transaction(fn () => $this->audit->record('account.erased', null, 'account', $sub, null, null, 'system:ventsso'));
        DB::connection('pgsql_owner')->table('user_profiles')->where('sub', $sub)->update([
            'name' => null, 'email' => null, 'ui_prefs' => '{}', 'last_workspace_id' => null,
            'timezone' => 'UTC', 'week_start' => null, 'erased_at' => now(), 'updated_at' => now(),
        ]);
        event(new AccountErased($sub));
        Log::info('account_erased', ['event' => 'account_erased', 'sub' => $sub]);
    }
}
