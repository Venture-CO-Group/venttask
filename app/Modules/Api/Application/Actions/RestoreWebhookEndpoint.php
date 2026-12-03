<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;

/** The Undo of deleting a webhook endpoint (rule 4): it comes back as it was, with its log. */
final class RestoreWebhookEndpoint implements Undoable
{
    public function __construct(private readonly ManageWebhookEndpoints $endpoints) {}

    public function undo(array $payload, WorkspaceContext $context): void
    {
        $this->endpoints->restore($context, (string) $payload['endpoint_id']);
    }
}
