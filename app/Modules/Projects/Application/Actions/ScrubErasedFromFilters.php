<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * spec 18 (H33, H19): an erased account's id leaves other people's saved filters ("assigned to …"),
 * in every workspace. The person's own views went with ProjectMemberships::forget.
 */
final class ScrubErasedFromFilters
{
    public function handle(AccountErased $event): void
    {
        DB::connection('pgsql_owner')->update(
            "update view_preferences
                set preferences = jsonb_set(preferences, '{filter,assignees}',
                    coalesce((select jsonb_agg(a) from jsonb_array_elements(preferences->'filter'->'assignees') a where a <> to_jsonb(?::text)), '[]'::jsonb)),
                    updated_at = now()
              where sub <> ?
                and jsonb_typeof(preferences->'filter'->'assignees') = 'array'
                and jsonb_exists(preferences->'filter'->'assignees', ?)",
            [$event->sub, $event->sub, $event->sub],
        );
        // M6.3 N1: a collapsed swimlane is a person's id too.
        DB::connection('pgsql_owner')->update(
            "update view_preferences
                set board = jsonb_set(board, '{lanes,collapsed}',
                    coalesce((select jsonb_agg(a) from jsonb_array_elements(board->'lanes'->'collapsed') a where a <> to_jsonb(?::text)), '[]'::jsonb)),
                    updated_at = now()
              where sub <> ?
                and jsonb_typeof(board->'lanes'->'collapsed') = 'array'
                and jsonb_exists(board->'lanes'->'collapsed', ?)",
            [$event->sub, $event->sub, $event->sub],
        );
    }
}
