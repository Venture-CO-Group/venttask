<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use LogicException;

/**
 * ADR-0019: the key-encryption keys by kid, and the active one. VENTTASK_TOKEN_KEK (the single key of
 * ADR-0010) is "k0", so v1 envelopes keep opening; VENTTASK_TOKEN_KEKS adds `kid:base64` pairs
 * (comma separated) and VENTTASK_TOKEN_KEK_ACTIVE (default k0) picks the key new secrets are sealed
 * with. Anything malformed makes the whole ring unusable (fail closed, nothing is sealed with a guess).
 * The keys never leave this object in a dump, a log context or a serialized payload.
 */
final class KeyRing
{
    public const LEGACY_KID = 'k0';

    public const KID_PATTERN = '/^[a-z0-9]{1,16}$/';

    /** @param array<string, string> $keys kid => 32 raw bytes */
    private function __construct(
        #[\SensitiveParameter] private readonly array $keys,
        private readonly ?string $active,
    ) {}

    public static function fromConfig(#[\SensitiveParameter] ?string $legacy, #[\SensitiveParameter] ?string $ring, ?string $active): self
    {
        $keys = [];
        $valid = true;
        if (is_string($legacy) && $legacy !== '') {
            $key = self::decode($legacy);
            $valid = $key !== null;
            $keys[self::LEGACY_KID] = (string) $key;
        }
        foreach (is_string($ring) && trim($ring) !== '' ? explode(',', $ring) : [] as $entry) {
            [$kid, $encoded] = array_pad(explode(':', trim($entry), 2), 2, null);
            $key = is_string($encoded) ? self::decode($encoded) : null;
            if ($key === null || preg_match(self::KID_PATTERN, (string) $kid) !== 1 || (isset($keys[$kid]) && ! hash_equals($keys[$kid], $key)) || self::reused($keys, (string) $kid, $key)) {
                $valid = false;

                continue;
            }
            $keys[(string) $kid] = $key;
        }
        $active = is_string($active) && trim($active) !== '' ? trim($active) : self::LEGACY_KID;

        return $valid && isset($keys[$active]) ? new self($keys, $active) : new self([], null);
    }

    public function usable(): bool
    {
        return $this->active !== null;
    }

    public function activeKid(): ?string
    {
        return $this->active;
    }

    /** @return list<string> (strval: PHP turns an all-digit kid such as "123" into an int array key) */
    public function kids(): array
    {
        return array_map(strval(...), array_keys($this->keys));
    }

    public function has(string $kid): bool
    {
        return isset($this->keys[$kid]);
    }

    public function key(string $kid): ?string
    {
        return $this->keys[$kid] ?? null;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['kids' => $this->kids(), 'active' => $this->active];
    }

    public function __serialize(): array
    {
        throw new LogicException('A key ring is never serialized.');
    }

    /**
     * The same key bytes under two kids would be a rotation in name only: the "old" kid could be
     * removed while the old key still opens everything. Such a ring is not usable.
     *
     * @param  array<string, string>  $keys
     */
    private static function reused(array $keys, string $kid, #[\SensitiveParameter] string $key): bool
    {
        foreach ($keys as $other => $existing) {
            if ((string) $other !== $kid && hash_equals($existing, $key)) {
                return true;
            }
        }

        return false;
    }

    private static function decode(#[\SensitiveParameter] string $encoded): ?string
    {
        $raw = base64_decode(trim($encoded), true);

        return is_string($raw) && strlen($raw) === 32 ? $raw : null;
    }
}
