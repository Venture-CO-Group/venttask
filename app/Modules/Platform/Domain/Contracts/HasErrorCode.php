<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/** An exception that carries the stable `code` of the { message, errors, code } error format. */
interface HasErrorCode
{
    public function errorCode(): string;
}
