<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use App\Modules\Platform\Domain\Contracts\ServiceTokens;
use App\Modules\Platform\Domain\ServiceCaller;

/**
 * No service-token verifier yet (HUMAN-QUEUE H36: the RS256 / JWKS verifier for ventSSO service
 * tokens waits for ventHub going live and a dependency decision): the internal API stays closed.
 * TODO ventHub
 */
final class NullServiceTokens implements ServiceTokens
{
    public function enabled(): bool
    {
        return false;
    }

    public function caller(string $bearer): ?ServiceCaller
    {
        return null;
    }
}
