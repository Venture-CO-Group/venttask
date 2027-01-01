<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * Writes for an import run (spec 11.3): labels from tags, custom fields from the source's fields,
 * and their values — quietly, inside the run's transaction and scope.
 */
interface FieldImports
{
    /**
     * Labels by name: an existing label of the same name (case-insensitive) is used — "merged".
     *
     * @param  list<string>  $names
     * @return array{0: array<string, string>, 1: list<string>} lower-case name → label id, and the ids created now
     */
    public function labels(WorkspaceContext $context, array $names): array;

    /** @param  list<string>  $labelIds  added to the task's labels (the ones it has stay) */
    public function tag(WorkspaceContext $context, string $taskId, array $labelIds): void;

    /**
     * A project's field of this name and type — the existing one, or a new one with these options
     * (missing options are added). Null when the project already has the most fields it may.
     *
     * @param  list<string>  $options
     * @param  array<string, string>  $colors  option name → colour, for the options it creates
     * @return array{id: string, created: bool, options: array<string, string>}|null options: name → option id
     */
    public function field(WorkspaceContext $context, string $projectId, string $name, string $type, array $options, array $colors = []): ?array;

    /**
     * Sets one value (replacing the task's earlier value of this field). Null or empty clears it.
     *
     * @param  string|list<string>|null  $value  text, number, Y-m-d, option names, or subs for person
     * @param  array<string, string>  $options  option name → id
     */
    public function value(WorkspaceContext $context, string $taskId, string $fieldId, string $type, string|array|null $value, array $options): void;

    /**
     * Undo of a run: the labels and fields it created go (soft-deleted, like a deletion in the UI).
     *
     * @param  list<string>  $labelIds
     * @param  list<string>  $fieldIds
     */
    public function remove(WorkspaceContext $context, array $labelIds, array $fieldIds): void;
}
