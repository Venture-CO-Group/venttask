<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 404 — missing, deleted, or not visible to this user (never 403 for what one cannot see). */
final class ResourceNotFound extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(404, 'Not found.');
    }

    public function errorCode(): string
    {
        return 'not_found';
    }
}
