<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * M6.13 (H19): a person-type custom field that named an erased account becomes empty. The value
 * row goes (a person field's row holds nothing else), so every reader sees "no value".
 */
final class ForgetErasedFieldValues
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->table('task_field_values')->where('value_sub', $event->sub)->delete();
    }
}
