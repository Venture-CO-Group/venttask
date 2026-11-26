<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Support;

use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Platform\Domain\ResourceNotFound;
use Illuminate\Database\Query\Builder;

/**
 * Places an item among its siblings with one write (ADR-0004). The neighbours come from the
 * database, not from the client: "after X" lands between X and whatever follows X *now*, so two
 * moves into the same gap from stale screens still get distinct, ordered keys. Callers serialise
 * moves of one list (advisory lock) so the read-then-write is not raced.
 */
final class Positions
{
    /**
     * @param  Builder  $siblings  the other items of the list (without the one being placed); any
     *                             select on it is replaced — only $column is read
     * @param  string|null  $afterId  place right after this sibling (wins over $beforeId)
     * @param  string|null  $beforeId  place right before this sibling; neither = at the end
     */
    public static function place(Builder $siblings, ?string $afterId, ?string $beforeId, string $idColumn = 'id', string $column = 'position'): string
    {
        if ($afterId !== null) {
            $lower = self::positionOf($siblings, $idColumn, $afterId, $column);
            $upper = (clone $siblings)->select($column)->where($column, '>', $lower)->orderBy($column)->value($column);

            return FractionalIndex::between($lower, is_string($upper) ? $upper : null);
        }

        if ($beforeId !== null) {
            $upper = self::positionOf($siblings, $idColumn, $beforeId, $column);
            $lower = (clone $siblings)->select($column)->where($column, '<', $upper)->orderByDesc($column)->value($column);

            return FractionalIndex::between(is_string($lower) ? $lower : null, $upper);
        }

        $last = (clone $siblings)->select($column)->orderByDesc($column)->value($column);

        return FractionalIndex::between(is_string($last) ? $last : null, null);
    }

    private static function positionOf(Builder $siblings, string $idColumn, string $id, string $column): string
    {
        $position = (clone $siblings)->select($column)->where($idColumn, $id)->value($column);
        if (! is_string($position)) {
            throw new ResourceNotFound;
        }

        return $position;
    }
}
