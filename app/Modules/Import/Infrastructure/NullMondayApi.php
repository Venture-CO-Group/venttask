<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\Contracts\MondayApi;
use App\Modules\Import\Domain\ImportRefused;
use App\Modules\Import\Domain\SecretToken;

/** Until the owner switches MONDAY_API_LIVE on (HUMAN-QUEUE H90): nothing leaves the server, and the wizard does not offer it. */
final class NullMondayApi implements MondayApi
{
    public function available(): bool
    {
        return false;
    }

    public function me(SecretToken $token): array
    {
        throw ImportRefused::apiUnavailable();
    }

    public function boards(SecretToken $token): array
    {
        throw ImportRefused::apiUnavailable();
    }

    public function board(SecretToken $token, string $boardId): array
    {
        throw ImportRefused::apiUnavailable();
    }

    public function updates(SecretToken $token, array $itemIds): array
    {
        return [];
    }

    public function users(SecretToken $token, array $ids): array
    {
        return [];
    }

    public function linksPerCall(): int
    {
        return 1;
    }

    public function downloadUrls(SecretToken $token, array $ids): array
    {
        return [];
    }

    public function download(SecretToken $token, string $url, int $maxBytes): ?string
    {
        return null;
    }
}
