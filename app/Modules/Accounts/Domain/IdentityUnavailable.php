<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 502 — ventSSO (the owner of the profile) did not take the change; nothing was saved here. */
final class IdentityUnavailable extends HttpException implements HasErrorCode
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(502, 'ventSSO did not save the change. Try again.', $previous);
    }

    public function errorCode(): string
    {
        return 'identity_unavailable';
    }
}
