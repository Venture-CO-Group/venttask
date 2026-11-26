<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\Undoable;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class DatabaseUndoTokens implements UndoTokens
{
    public const TTL_SECONDS = 60;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Container $container,
    ) {}

    public function issue(string $undoable, array $payload): IssuedUndo
    {
        if (! is_subclass_of($undoable, Undoable::class)) {
            throw new InvalidArgumentException("{$undoable} is not Undoable.");
        }

        $context = $this->container->bound(WorkspaceContext::class) ? $this->container->make(WorkspaceContext::class) : null;
        if (! $context instanceof WorkspaceContext || $context->workspaceId === null) {
            throw new LogicException('Undo tokens are issued inside a workspace-scoped Action.');
        }

        // 256 random bits, URL-safe; only the hash is stored.
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = now()->addSeconds(self::TTL_SECONDS);

        $this->db->table('undo_tokens')->insert([
            'id' => (string) Str::ulid(),
            'workspace_id' => $context->workspaceId,
            'token_hash' => hash('sha256', $token),
            'sub' => $context->sub,
            'undoable' => $undoable,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'expires_at' => $expiresAt,
            'created_at' => now(),
        ]);

        return new IssuedUndo($token, $expiresAt);
    }
}
