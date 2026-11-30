<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/** M6.8 G1: the person's connected Google account for the personal data export — never the token. */
final class CloudDriveData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'cloud_drive';
    }

    public function for(string $sub): array
    {
        return [
            'connections' => array_map(fn (object $r): array => [
                'id' => (string) $r->id,
                'provider' => (string) $r->provider,
                'account_email' => $r->account_email === null ? null : (string) $r->account_email,
                'account_domain' => $r->account_domain === null ? null : (string) $r->account_domain,
                'scopes' => array_values(array_filter(explode(' ', (string) $r->scopes))),
                'created_at' => (string) $r->created_at,
                'revoked_at' => $r->revoked_at === null ? null : (string) $r->revoked_at,
                'last_used_at' => $r->last_used_at === null ? null : (string) $r->last_used_at,
            ], $this->db->select('select id, provider, account_email, account_domain, scopes, created_at, revoked_at, last_used_at from oauth_connections where sub = ? order by created_at', [$sub])),
        ];
    }
}
