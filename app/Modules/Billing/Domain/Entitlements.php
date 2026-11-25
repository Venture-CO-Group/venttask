<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain;

final readonly class Entitlements
{
    /**
     * @param  array<string, int|bool>  $values
     */
    public function __construct(public array $values) {}

    public function int(string $key): int
    {
        return (int) ($this->values[$key] ?? 0);
    }

    public function enabled(string $key): bool
    {
        return (bool) ($this->values[$key] ?? false);
    }
}
