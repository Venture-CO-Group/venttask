<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 409 — something the Undo would put back has been changed by someone since; nothing is undone. */
final class UndoConflict extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(409, 'Changed in the meantime: nothing was undone.');
    }

    public function errorCode(): string
    {
        return 'undo_conflict';
    }
}
