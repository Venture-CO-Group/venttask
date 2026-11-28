<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * M5.4: the page the service worker keeps for when there is no network. It carries no data — the
 * same answer for everyone, in the reader's language — so a shared device leaks nothing.
 */
final class OfflinePageController
{
    public function __invoke(): Response
    {
        return Inertia::render('Errors/Status', ['status' => 0, 'reference' => null]);
    }
}
