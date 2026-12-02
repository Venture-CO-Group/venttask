<?php

declare(strict_types=1);

namespace App\Modules\Realtime\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * Spec 18 (M7.10): an erased account is no longer the author of any CRDT update, snapshot or
 * checkpoint (every workspace at once, as the owner role). The logs themselves carry no identity
 * (a Yjs client id is random per session); where the erasure relabelled a mention in a description,
 * the nightly crdt:prune sees the changed text, starts a new epoch and drops the old log.
 */
final class ForgetErasedCrdtAuthors
{
    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->table('crdt_updates')->where('author_sub', $event->sub)->update(['author_sub' => null]);
        $owner->table('crdt_snapshots')->where('author_sub', $event->sub)->update(['author_sub' => null]);
        $owner->table('crdt_subjects')->where('checkpoint_by', $event->sub)->update(['checkpoint_by' => null]);
    }
}
