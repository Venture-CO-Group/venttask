<?php

declare(strict_types=1);

namespace App\Modules\Projects\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** 403 — a status update is edited only by its author, within 15 minutes of posting it (dev note 2). */
final class StatusUpdateLocked extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(403, 'This status update can no longer be edited.');
    }

    public function errorCode(): string
    {
        return 'edit_window_closed';
    }
}
