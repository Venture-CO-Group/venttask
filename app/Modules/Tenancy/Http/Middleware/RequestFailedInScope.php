<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** @internal carries a failed response out of the scope transaction so that it rolls back */
final class RequestFailedInScope extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('Request failed inside the workspace scope.');
    }
}
