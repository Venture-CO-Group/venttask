<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

/**
 * The stored bytes of tasks' attachments. When tasks are deleted for good their file rows go with
 * them (cascade) — so whoever deletes them calls this first, in the same transaction: the objects
 * (and thumbnails) are removed from storage once that transaction commits. "For good" means the
 * bytes too (spec 8.5).
 */
interface TaskFileBytes
{
    /**
     * @param  list<string>  $taskIds
     * @return int objects scheduled for removal
     */
    public function release(array $taskIds): int;
}
