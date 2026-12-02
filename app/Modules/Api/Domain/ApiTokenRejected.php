<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 401 — revoked, expired, unknown, mistyped or malformed key, or its owner no longer has access.
 * One answer for all of them: nothing tells a caller which it was (the key never appears in it).
 */
final class ApiTokenRejected extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(401, 'The API key is not valid.', null, ['WWW-Authenticate' => 'Bearer']);
    }

    public function errorCode(): string
    {
        return 'api_token_invalid';
    }
}
