<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\ServiceCaller;

/**
 * Verifies a ventSSO client_credentials token another Venture service presents to the internal API
 * (spec 17: /api/internal/v1). The Null driver knows no caller: the internal API stays closed (404).
 */
interface ServiceTokens
{
    /** Whether a verifier is configured at all (false: the internal API does not exist). */
    public function enabled(): bool;

    /** The calling service, or null for a token that is not valid, current and for this audience. */
    public function caller(string $bearer): ?ServiceCaller;
}
