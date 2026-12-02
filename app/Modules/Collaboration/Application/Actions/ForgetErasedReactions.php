<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * M6.13 (H19): an erased account's reactions on comments and posts go, and so do the mention rows
 * that pointed at them (the mention in the text itself reads "Deleted user": RelabelErasedMentions).
 */
final class ForgetErasedReactions
{
    public function handle(AccountErased $event): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach (['comment_reactions', 'post_reactions', 'mentions'] as $table) {
            $owner->table($table)->where('sub', $event->sub)->delete();
        }
    }
}
