<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 403 — a read key asked for anything but GET / HEAD. */
final class ApiTokenReadOnly extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(403, 'This API key can only read.');
    }

    public function errorCode(): string
    {
        return 'api_token_read_only';
    }
}
