<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Jobs;

use App\Modules\Import\Application\Actions\ApiConnection;
use App\Modules\Import\Application\Actions\AsanaConnection;

/** One chosen Asana project. */
final class FetchAsanaProject extends FetchSnapshot
{
    protected function connection(): ApiConnection
    {
        return app(AsanaConnection::class);
    }
}
