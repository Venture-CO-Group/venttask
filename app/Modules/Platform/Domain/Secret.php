<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use JsonSerializable;
use LogicException;
use Stringable;

/**
 * A secret in memory (an OAuth refresh or access token, ADR-0010): it never shows in a log, an
 * exception, a dump, JSON or a queued job — only reveal() gives it, to the HTTP client and the sealer.
 */
final class Secret implements JsonSerializable, Stringable
{
    public function __construct(#[\SensitiveParameter] private readonly string $value) {}

    public function reveal(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return '[secret]';
    }

    /** @return array{secret: string} */
    public function __debugInfo(): array
    {
        return ['secret' => '[secret]'];
    }

    public function jsonSerialize(): string
    {
        return '[secret]';
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('A secret is never serialised.');
    }
}
