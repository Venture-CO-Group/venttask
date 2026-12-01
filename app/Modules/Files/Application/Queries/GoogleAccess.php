<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use Illuminate\Database\ConnectionInterface;

/**
 * M6.10 (Figma 161:26638 "waiting for Google admin approval"): whether Google already let one of
 * these people link an account of one of these Google Workspace domains — proof that the domain's
 * admin allows the ventTask app. Reads the platform-level oauth_connections (live rows only); says
 * nothing about who.
 */
final class GoogleAccess
{
    public function __construct(private readonly ConnectionInterface $db) {}

    /**
     * @param  list<string>  $subs
     * @param  list<string>  $domains
     */
    public function granted(array $subs, array $domains, ?ConnectionInterface $on = null): bool
    {
        if ($subs === [] || $domains === []) {
            return false;
        }

        return ($on ?? $this->db)->table('oauth_connections')->where('provider', 'google')->whereNull('revoked_at')
            ->whereIn('sub', $subs)->whereIn('account_domain', $domains)->exists();
    }
}
