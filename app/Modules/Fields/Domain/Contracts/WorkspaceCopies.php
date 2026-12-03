<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M7.13 (ADR-0026): a task's labels and custom-field values on their way into another workspace —
 * read by name in the source's scope, matched by name there (never by id: ids do not travel).
 *
 * @phpstan-type FieldCopy array{name: string, type: string, text: string|null, number: float|null, date: string|null, bool: bool|null, subs: list<string>, options: list<string>}
 * @phpstan-type Extras array{labels: list<string>, fields: list<FieldCopy>}
 */
interface WorkspaceCopies
{
    /**
     * In the source's scope: the task's live labels (names) and its values of live fields (by name,
     * type and option names) — of $projectIds only: the projects the task is in now and the caller
     * may see (rule 2), so a private project's fields never travel.
     *
     * @param  list<string>  $projectIds
     * @return Extras
     */
    public function read(string $taskId, array $projectIds): array;

    /**
     * In the target's scope: labels by name (case-insensitive) — a missing one is created when
     * $createLabels, otherwise left out; values onto the project's field of the same name (case-
     * insensitive) and type — no such field, an option it lacks, or a person who may not be named
     * there: left out. Without a project every value is left out (fields belong to a project).
     *
     * @param  Extras  $extras
     * @param  callable(string): bool  $personAllowed  may this account stand in a person field there
     * @return array{labels: list<string>, fields: list<string>} the names left out
     */
    public function write(WorkspaceContext $context, string $taskId, ?string $projectId, array $extras, bool $createLabels, callable $personAllowed): array;
}
