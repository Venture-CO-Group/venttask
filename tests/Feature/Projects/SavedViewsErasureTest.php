<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * M7.3 (spec 18, H19): an erased account's personal saved views go; a shared view stays with the
 * project but loses its author; every view's filters forget the person (assignee filter and person
 * custom-field filter), the way ScrubErasedFromFilters does it for view_preferences.
 *
 * The listener runs on the owner connection across workspaces, so this test commits its own rows
 * and cleans them up — no DatabaseTransactions.
 */
it('forgets an erased account in saved views', function () {
    $t = Api::team();
    $ws = $t['ws'];
    $gone = $t['member2'];
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Views', 'visibility' => 'workspace'], Api::key())->assertCreated()->json('data.id');
    $field = (string) Str::ulid();
    $create = function (string $as, bool $shared, array $config) use ($ws, $project): string {
        $this->actingAs(Api::user($as));

        return $this->postJson(Api::url($ws, "projects/{$project}/saved-views"), ['name' => 'V', 'view_type' => 'list', 'config' => $config, 'shared' => $shared], Api::key())->assertCreated()->json('data.id');
    };
    $theirs = $create($gone, false, ['filter' => ['assignees' => [$gone]]]);
    $theirShared = $create($gone, true, ['filter' => ['assignees' => [$gone]]]);
    $others = $create($t['owner'], false, ['filter' => ['assignees' => [$gone, $t['owner']], 'fields' => [$field => $gone, (string) Str::ulid() => 'opt']], 'lanes' => ['by' => 'assignee']]);
    $untouched = $create($t['owner'], true, ['filter' => ['assignees' => [$t['owner']]]]);

    $owner = DB::connection('pgsql_owner');
    try {
        event(new AccountErased($gone));

        $config = fn (string $id): array => json_decode((string) $owner->table('saved_views')->where('id', $id)->value('config'), true);
        expect($owner->table('saved_views')->where('id', $theirs)->exists())->toBeFalse()
            ->and($owner->table('saved_views')->where('id', $theirShared)->value('owner_sub'))->toBeNull()
            ->and($config($theirShared)['filter']['assignees'])->toBe([])
            // A changed view moves its version on: a stale screen cannot write the person back.
            ->and((int) $owner->table('saved_views')->where('id', $theirShared)->value('version'))->toBeGreaterThan(1)
            ->and($config($others)['filter']['assignees'])->toBe([$t['owner']])
            ->and($config($others)['filter']['fields'])->not->toHaveKey($field)->toHaveCount(1)
            ->and((int) $owner->table('saved_views')->where('id', $untouched)->value('version'))->toBe(1)
            ->and($owner->table('saved_views')->where('workspace_id', $ws['id'])->whereRaw('config::text like ?', ['%'.$gone.'%'])->count())->toBe(0)
            ->and($owner->table('saved_views')->where('owner_sub', $gone)->count())->toBe(0);
    } finally {
        $owner->table('saved_views')->where('workspace_id', $ws['id'])->delete();
    }
});
