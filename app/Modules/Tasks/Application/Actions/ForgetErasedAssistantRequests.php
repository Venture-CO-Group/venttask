<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * spec 18 (H33), M6.9: the AI assistant's request rows hold no content, only who asked — an erased
 * account's rows lose the sub (the counts stay for the workspace's monthly quota).
 */
final class ForgetErasedAssistantRequests
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('ai_requests')->where('sub', $event->sub)->update(['sub' => null]);
    }
}
