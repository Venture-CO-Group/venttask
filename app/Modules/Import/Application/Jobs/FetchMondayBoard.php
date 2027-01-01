<?php

declare(strict_types=1);

namespace App\Modules\Import\Application\Jobs;

use App\Modules\Import\Application\Actions\ApiConnection;
use App\Modules\Import\Application\Actions\MondayConnection;

/** One chosen monday.com board. */
final class FetchMondayBoard extends FetchSnapshot
{
    protected function connection(): ApiConnection
    {
        return app(MondayConnection::class);
    }
}
