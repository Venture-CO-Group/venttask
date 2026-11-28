<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain;

use JsonSerializable;
use LogicException;
use Stringable;

/**
 * An Asana personal access token in memory (ADR-0010): it never shows in a log, an exception, a
 * dump, JSON or a queued job — only reveal() gives it, to the HTTP client and to the sealer.
 */
final class SecretToken implements JsonSerializable, Stringable
{
    public function __construct(#[\SensitiveParameter] private readonly string $value) {}

    public function reveal(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return '[token]';
    }

    /** @return array{token: string} */
    public function __debugInfo(): array
    {
        return ['token' => '[token]'];
    }

    public function jsonSerialize(): string
    {
        return '[token]';
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('A token is never serialised (ADR-0010).');
    }
}
