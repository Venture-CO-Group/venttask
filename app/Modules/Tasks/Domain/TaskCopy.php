<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

/**
 * M7.13 (ADR-0026): what one task carries out of its workspace — read in the source's scope, written
 * in the target's. No id of the source travels in it: not the task's, not a project's, label's,
 * field's or option's (labels, fields and options go by name), not a linked task's (a link is
 * already "#"). The accounts it names (assignees, mentions, person fields) are global identities;
 * the target keeps only those who are its members.
 *
 * @phpstan-import-type Extras from \App\Modules\Fields\Domain\Contracts\WorkspaceCopies
 */
final readonly class TaskCopy
{
    /**
     * @param  array<string, mixed>|null  $description  Tiptap JSON with every task link already "#"
     * @param  list<string>  $assignees
     * @param  Extras  $extras
     * @param  list<self>  $subtasks
     */
    public function __construct(
        public string $title,
        public string $type,
        public string $priority,
        public ?array $description,
        public ?string $startOn,
        public ?string $dueOn,
        public ?string $dueAt,
        public array $assignees,
        public array $extras,
        public array $subtasks,
    ) {}

    /** The task and its subtree. */
    public function count(): int
    {
        return 1 + array_sum(array_map(fn (self $sub): int => $sub->count(), $this->subtasks));
    }
}
