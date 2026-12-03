<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Api\Domain\Contracts\DnsResolver;

/** Tests only: a DNS of fixed answers; a name may answer differently on each look-up (rebinding). */
final class FakeDnsResolver implements DnsResolver
{
    /** @var array<string, list<list<string>>> host → answers in order (the last one repeats) */
    private array $answers = [];

    /** @var list<string> */
    public array $asked = [];

    /** @param list<string> ...$answers */
    public function set(string $host, array ...$answers): self
    {
        $this->answers[$host] = array_values($answers);

        return $this;
    }

    public function resolve(string $host): array
    {
        $this->asked[] = $host;
        $answers = $this->answers[$host] ?? [[]];

        return count($answers) > 1 ? array_shift($this->answers[$host]) : $answers[0];
    }
}
