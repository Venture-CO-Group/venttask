<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.6 E4: another module turns something into a subtask (a proofing pin → "Make subtask"). The
 * same rules as adding one by hand: the person must be able to edit the parent (404 / 403).
 */
interface SubtaskWriter
{
    /**
     * @param  array<mixed>|null  $description  Tiptap JSON (checked against the allowlist)
     * @return array{id: string, title: string}
     */
    public function create(WorkspaceContext $context, string $parentId, string $title, ?array $description): array;
}
