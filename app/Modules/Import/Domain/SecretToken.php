<?php

declare(strict_types=1);

namespace App\Modules\Import\Domain;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Stringable;

/**
 * An Asana or monday.com personal token in memory (ADR-0010): it never shows in a log, an exception, a
 * dump, JSON or a queued job — only reveal() gives it, to the HTTP client and to the sealer.
 */
final class SecretToken implements JsonSerializable, Stringable
{
    /** One line of visible ASCII: anything else would end up, token and all, in an HTTP client's "invalid header" exception. */
    public function __construct(#[\SensitiveParameter] private readonly string $value)
    {
        if (preg_match('/\A[\x21-\x7E]+\z/', $value) !== 1) {
            throw new InvalidArgumentException('This is not a token.');
        }
    }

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
