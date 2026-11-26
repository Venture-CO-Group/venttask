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

it('generates ULIDs that are not guessable: 80 random bits, not a counter', function () {
    $a = (string) Str::ulid();
    usleep(2000);
    $b = (string) Str::ulid();

    // Different milliseconds: the random parts (last 16 chars) must not be neighbours.
    expect(substr($a, 10))->not->toBe(substr($b, 10));
    expect(levenshtein(substr($a, 10), substr($b, 10)))->toBeGreaterThan(4);
});
