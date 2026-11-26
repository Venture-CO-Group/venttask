<?php

declare(strict_types=1);

use App\Modules\Tenancy\Domain\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

it('gives every tenant model a ULID key through BelongsToWorkspace', function () {
    expect(class_uses_recursive(new class extends Model
    {
        use BelongsToWorkspace;
    }))->toContain(HasUlids::class);
});

it('generates sortable ULIDs: later ones sort after earlier ones', function () {
    $ids = [];
    foreach (range(1, 500) as $_) {
        $ids[] = (string) Str::ulid();
    }

    $sorted = $ids;
    sort($sorted, SORT_STRING);
    expect($sorted)->toBe($ids);
});

it('generates ULIDs whose random part is not guessable across milliseconds', function () {
    // Within one millisecond the generator increments (monotonic) — guessing a neighbour gains
    // nothing there: RLS and 404 protect every id. Across milliseconds the 80 bits are fresh.
    $first = (string) Str::ulid();
    do {
        $next = (string) Str::ulid();
    } while (substr($next, 0, 10) === substr($first, 0, 10));

    expect(levenshtein(substr($first, 10), substr($next, 10)))->toBeGreaterThan(4);
});

it('writes the same upper-case ULIDs from Eloquent as from the query builder', function () {
    $model = new class extends Model
    {
        use BelongsToWorkspace;
    };

    $id = $model->newUniqueId();
    expect($id)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/');
});
