<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use Illuminate\Support\Str;

/** The request id of the structured log and the audit trail (CLAUDE.md conventions). */
final class RequestId
{
    private ?string $id = null;

    public function set(string $id): void
    {
        $this->id = $id;
    }

    public function current(): string
    {
        return $this->id ??= (string) Str::ulid();
    }

    public static function isWellFormed(string $candidate): bool
    {
        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $candidate) === 1;
    }
}
