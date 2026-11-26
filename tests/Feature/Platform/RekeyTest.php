<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Support\Rekey;
use App\Modules\Platform\Domain\FractionalIndex;
use Illuminate\Support\Facades\DB;

it('renumbers every list with valid keys and keeps each list in its order', function () {
    DB::connection('pgsql_owner')->statement('create temporary table rekey_probe (id text primary key, list text, parent text, position varchar(255) collate "C")');
    $old = ['V', 'k', 's', 'zzzzzzzzzV', 'zzzzzzzzzzk', 'F']; // the old scheme, out of insert order
    foreach ($old as $i => $key) {
        DB::connection('pgsql_owner')->table('rekey_probe')->insert(['id' => "a{$i}", 'list' => 'A', 'parent' => null, 'position' => $key]);
        DB::connection('pgsql_owner')->table('rekey_probe')->insert(['id' => "b{$i}", 'list' => 'B', 'parent' => 'p', 'position' => $key]);
    }
    $before = DB::connection('pgsql_owner')->table('rekey_probe')->where('list', 'A')->orderByRaw('position collate "C"')->pluck('id')->all();

    Rekey::table(DB::connection('pgsql_owner'), 'rekey_probe', ['list'], 'parent is null');

    $after = DB::connection('pgsql_owner')->table('rekey_probe')->where('list', 'A')->orderByRaw('position collate "C"')->get();
    expect($after->pluck('id')->all())->toBe($before)
        ->and($after->pluck('position')->all())->toBe(array_map(FractionalIndex::nth(...), range(0, 5)))
        // Rows outside the condition are left alone.
        ->and(DB::connection('pgsql_owner')->table('rekey_probe')->where('list', 'B')->pluck('position')->sort()->values()->all())->toBe(collect($old)->sort()->values()->all());
    // And a new key fits after the renumbered list.
    expect(FractionalIndex::between($after->last()->position, null))->toBe('a6');
});
