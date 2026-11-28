<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\Contracts\TokenSealer;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;
use Illuminate\Support\Facades\Log;

final class NullTokenSealer implements TokenSealer
{
    public function available(): bool
    {
        return false;
    }

    public function seal(SecretToken $token, string $aad): string
    {
        Log::info('import.token_sealer_missing', ['event' => 'import.token_sealer_missing', 'todo' => 'venture/crypto-core — HUMAN-QUEUE H28']);

        throw ImportRefused::apiUnavailable();
    }

    public function open(string $sealed, string $aad): SecretToken
    {
        throw ImportRefused::apiUnavailable();
    }
}
