<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/** Who follows a task (spec 8.1): they hear about it in their Inbox (M2.3). */
interface Followers
{
    /** @param  list<string>  $subs  added once each; following twice is following */
    public function add(WorkspaceContext $context, string $taskId, array $subs): void;

    public function remove(WorkspaceContext $context, string $taskId, string $sub): void;

    /** @return list<string> */
    public function of(string $taskId): array;
}
