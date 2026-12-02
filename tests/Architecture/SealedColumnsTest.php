<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\SealedColumn;
use App\Modules\Platform\Domain\SealedColumns;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

/*
 * ADR-0019: a sealed column joins the schema only through the SealedColumns registry — otherwise
 * secrets:rewrap would skip it and secrets:kek-status would call an old KEK removable while that
 * column still needs it. Every *_sealed column of the migrated schema must be registered.
 */
it('registers every *_sealed column of the schema for the KEK rotation', function () {
    $schema = collect(DB::connection('pgsql_owner')->select(
        "select table_name, column_name from information_schema.columns where table_schema = 'public' and column_name like '%\\_sealed' and table_name not like 'kek\\_rotation\\_test\\_%'"
    ))->map(fn (object $c): string => "{$c->table_name}.{$c->column_name}")->sort()->values()->all();
    $registered = collect(app(SealedColumns::class)->all())->map(fn (SealedColumn $c): string => $c->name())->sort()->values()->all();

    expect($schema)->not->toBeEmpty()->and($registered)->toBe($schema);
});
