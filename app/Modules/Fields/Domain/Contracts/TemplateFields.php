<?php

declare(strict_types=1);

namespace App\Modules\Fields\Domain\Contracts;

use App\Modules\Tenancy\Domain\WorkspaceContext;

/**
 * M6.5 T6: a template's custom fields and labels. snapshot() reads a project's fields and what
 * these tasks carry (never a person field's value: people are not part of a template); apply()
 * writes them for the tasks a template just created — quietly, inside the caller's transaction.
 */
interface TemplateFields
{
    /**
     * @param  list<string>  $taskIds
     * @return array{
     *     fields: list<array{ref: string, id: string, name: string, type: string, show_on_cards: bool, options: list<array{name: string, color: string}>}>,
     *     labels: list<array{name: string, color: string}>,
     *     tasks: array<string, array{labels: list<string>, values: list<array<string, mixed>>}>
     * }  values: {field: ref, text | number | date (Y-m-d) | bool | options (names)}
     */
    public function snapshot(?string $projectId, array $taskIds): array;

    /**
     * Labels are matched by name in the workspace (an existing one is used, a missing one made with
     * the template's colour); fields by name and type in the project — a missing one is made only
     * when $createFields (a new project from a template), else its values are left out.
     *
     * @param  list<array{ref: string, name: string, type: string, show_on_cards: bool, options: list<array{name: string, color: string}>}>  $fields
     * @param  list<array{name: string, color: string}>  $labels
     * @param  array<string, array{labels: list<string>, values: list<array<string, mixed>>}>  $assignments  task id → labels and values (dates as Y-m-d)
     * @return array{labels: list<string>, fields: array<string, string>} the labels made now; field ref → field id in the project
     */
    public function apply(WorkspaceContext $context, ?string $projectId, array $fields, array $labels, array $assignments, bool $createFields): array;

    /**
     * The Undo of an applied template: the labels it made go (soft-deleted, like in Settings).
     *
     * @param  list<string>  $labelIds
     */
    public function forget(WorkspaceContext $context, array $labelIds): void;
}
