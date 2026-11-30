<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Session\Session;

/**
 * M6.7 E5 (Figma 136:17063 dev note 1): signing out unsubscribes the browsers subscribed in that
 * session — on a shared device the next person never gets the previous one's pushes. The browser
 * drops its own subscription too (pwa.ts, and Clear-Site-Data unregisters the service worker).
 */
final class ForgetSignedOutDevices
{
    public function __construct(
        private readonly ManagePushDevices $devices,
        private readonly Session $session,
    ) {}

    public function handle(Logout $event): void
    {
        $sub = $event->user?->getAuthIdentifier();
        $ids = array_values(array_filter((array) $this->session->get(ManagePushDevices::SESSION_KEY, []), 'is_string'));
        if (is_string($sub) && $ids !== []) {
            $this->devices->forgetDevices($sub, $ids);
        }
        $this->session->forget(ManagePushDevices::SESSION_KEY);
    }
}
