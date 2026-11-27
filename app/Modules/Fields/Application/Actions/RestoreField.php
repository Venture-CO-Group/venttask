<?php

declare(strict_types=1);

namespace App\Modules\Fields\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a custom field (rule 4): the field and its values are back. */
final class RestoreField implements Undoable
{
    public function __construct(private readonly ManageFields $fields) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->fields->restore($context, (string) $payload['field_id']);
    }
}
