<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Modules\Platform\Domain\Contracts\OutboxEvent;
use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/** Probe event for the outbox tests. */
final class ProbeHappened implements OutboxEvent
{
    public function __construct(public readonly string $eventId, public readonly string $label, public readonly ?string $workspace = null) {}

    public static function make(string $label, ?string $workspace = null): self
    {
        return new self('', $label, $workspace);
    }

    public function outboxPayload(): array
    {
        return ['label' => $this->label, 'workspace' => $this->workspace];
    }

    public static function fromOutbox(string $eventId, array $payload): static
    {
        return new self($eventId, (string) $payload['label'], isset($payload['workspace']) ? (string) $payload['workspace'] : null);
    }
}

/** Probe destructive action: "deletes" by renaming the workspace; undo restores the name. */
final class ProbeRename implements Undoable
{
    public static array $undone = [];

    /** @var list<WorkspaceContext> */
    public static array $contexts = [];

    public function undo(array $payload, WorkspaceContext $context): void
    {
        self::$undone[] = $payload;
        self::$contexts[] = $context;
        DB::table('workspaces')->where('id', $payload['workspace_id'])->update(['name' => $payload['previous_name']]);
    }
}
