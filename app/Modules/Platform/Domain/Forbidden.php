<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 403 — the user sees the resource but their role does not allow this action. */
final class Forbidden extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(403, 'This action is not allowed for your role.');
    }

    public function errorCode(): string
    {
        return 'forbidden';
    }
}
