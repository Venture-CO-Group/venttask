<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `/` — the front door (owner decision 2026-12-26). The ventSuite's one marketing landing lives on
 * ventureco.app; task.ventureco.app opens the app itself: everyone goes to /app, which signs a
 * guest in through ventSSO first. Only an invitee who opened their link (the invitation pages keep
 * it as url.intended) is led back to it, so the way to "Accept invitation" is not lost.
 */
final class FrontDoorController
{
    public function __invoke(Request $request): RedirectResponse
    {
        if ($request->user() === null) {
            $intended = (string) $request->session()->get('url.intended', '');
            $prefix = rtrim(url('/'), '/');
            if (str_starts_with($intended, $prefix.'/')
                && preg_match('#^/(join/[A-Za-z0-9]{32}|invite/[A-Za-z0-9]{48})$#', substr($intended, strlen($prefix)), $m) === 1) {
                return redirect('/'.$m[1]);
            }
        }

        return redirect('/app');
    }
}
