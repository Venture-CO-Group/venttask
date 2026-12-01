<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

/**
 * The stored bytes of project posts' attachments (M6.10 extra 1). When projects are deleted for
 * good their posts — and so the posts' file rows — go with them (cascade), so whoever deletes them
 * calls this first, in the same transaction: the objects are removed from storage once that
 * transaction commits (closing review B2: no orphaned object in storage).
 */
interface PostFileBytes
{
    /**
     * @param  list<string>  $projectIds
     * @return int objects scheduled for removal
     */
    public function releaseProjects(array $projectIds): int;
}
