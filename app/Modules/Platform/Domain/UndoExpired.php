<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 410: the token was already used or its 60 s are over. */
final class UndoExpired extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(410, 'The undo window has closed.');
    }

    public function errorCode(): string
    {
        return 'undo_expired';
    }
}
