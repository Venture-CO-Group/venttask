<?php

declare(strict_types=1);

namespace App\Modules\Collaboration\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * The task timeline (spec 8.2, 15.2): append-only lines — who changed what, from what to what.
 * Called inside the transaction of the change, so a change and its line exist together or not at all.
 */
interface ActivityLog
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(WorkspaceContext $context, string $taskId, string $kind, ?array $before, ?array $after): void;

    /**
     * M6.9 (ADR-0016): runs $work with the lines it writes folded into ONE line per task, kind
     * "assistant" — "created / changed with ventTask AI on behalf of …" (the actor stays the person
     * who applied the plan). Written when $work returns, inside the same transaction; nothing when it
     * throws.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function asAssistant(callable $work): mixed;

    /**
     * M7.8 (ADR-0022): runs $work with every line it writes marked as done by the automation rule
     * ($ruleId, its name at that moment) — the actor stays the rule's creator, on whose behalf it ran.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function asAutomation(string $ruleId, string $name, callable $work): mixed;
}
