<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * Spec 18 (M7 closing): an erased account no longer appears as the one who turned a public board link on
 * (every workspace at once, as the owner role). The link itself is the project's and stays.
 */
final class ForgetErasedPublicBoardLinks
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('public_board_links')->where('created_by', $event->sub)->update(['created_by' => null]);
    }
}
