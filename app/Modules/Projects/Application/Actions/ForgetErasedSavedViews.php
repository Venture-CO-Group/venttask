<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application\Actions;

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;

/**
 * M7.3 (spec 18, H19): an erased account's personal saved views go (only they saw them); a shared
 * view stays with the project and loses its author; every view's filters forget the person — the
 * assignee filter and a person custom-field filter — like ScrubErasedFromFilters for
 * view_preferences. A changed view moves its version on, so a stale screen gets 409, not a rewrite.
 */
final class ForgetErasedSavedViews
{
    public function handle(AccountErased $event): void
    {
        $db = DB::connection('pgsql_owner');
        $db->transaction(function () use ($db, $event): void {
            $db->table('saved_views')->where('owner_sub', $event->sub)->where('shared', false)->delete();
            $db->table('saved_views')->where('owner_sub', $event->sub)->update(['owner_sub' => null, 'version' => DB::raw('version + 1'), 'updated_at' => now()]);
            $db->update(
                "update saved_views
                    set config = jsonb_set(config, '{filter,assignees}',
                        coalesce((select jsonb_agg(a) from jsonb_array_elements(config->'filter'->'assignees') a where a <> to_jsonb(?::text)), '[]'::jsonb)),
                        version = version + 1, updated_at = now()
                  where jsonb_typeof(config->'filter'->'assignees') = 'array'
                    and jsonb_exists(config->'filter'->'assignees', ?)",
                [$event->sub, $event->sub],
            );
            // A person custom field's filter value (field id → the person's sub).
            $db->update(
                "update saved_views
                    set config = jsonb_set(config, '{filter,fields}',
                        coalesce((select jsonb_object_agg(f.key, f.value) from jsonb_each(config->'filter'->'fields') f where f.value <> to_jsonb(?::text)), '{}'::jsonb)),
                        version = version + 1, updated_at = now()
                  where jsonb_typeof(config->'filter'->'fields') = 'object'
                    and exists (select 1 from jsonb_each(config->'filter'->'fields') f where f.value = to_jsonb(?::text))",
                [$event->sub, $event->sub],
            );
        });
    }
}
