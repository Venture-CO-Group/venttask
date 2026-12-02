<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

use App\Modules\Platform\Domain\Contracts\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 402 — the workspace's plan has no API access (entitlement api.enabled off). Rule 10: nothing is
 * deleted or locked out — existing keys still read; only writing and new keys wait for the plan.
 */
final class ApiNotEntitled extends HttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(402, 'API access is not part of this workspace\'s plan.');
    }

    public function errorCode(): string
    {
        return 'api_not_entitled';
    }
}
