<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

/**
 * M7.2 (c): the stored bytes of project docs' images and attachments. When pages are deleted for
 * good (the doc trash's 30-day purge) or their project is, the file rows go with them (cascade), so
 * whoever deletes them calls this first, in the same transaction: the objects are removed from
 * storage once that transaction commits (no orphaned object — the PostFileBytes pattern).
 */
interface DocFileBytes
{
    /**
     * @param  list<string>  $docIds
     * @return int objects scheduled for removal
     */
    public function releaseDocs(array $docIds): int;

    /**
     * @param  list<string>  $projectIds
     * @return int objects scheduled for removal
     */
    public function releaseProjects(array $projectIds): int;
}
