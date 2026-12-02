<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;

/**
 * Settings → API keys (Figma 167:26622, dev note 1): a member sees their own keys, an owner / admin
 * every member's (with whose it is). Never the secret: the prefix only. Expired and revoked keys stay
 * listed (dimmed) for keep_days, then are pruned. Runs inside the request's workspace scope (RLS).
 */
final class ApiTokenList
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
    ) {}

    public static function seesAll(WorkspaceContext $context): bool
    {
        return in_array($context->role, ['owner', 'admin'], true);
    }

    /** @return list<array<string, mixed>> */
    public function handle(WorkspaceContext $context): array
    {
        $cutoff = now()->subDays((int) config('venttask.api.keep_days'));
        $query = $this->db->table('api_tokens')
            ->where(fn ($q) => $q->whereNull('revoked_at')->orWhere('revoked_at', '>=', $cutoff))
            ->where('expires_at', '>=', $cutoff)
            ->orderByDesc('created_at')->orderByDesc('id');
        if (! self::seesAll($context)) {
            $query->where('owner_sub', $context->sub);
        }

        return $this->present($context, $query->get()->all());
    }

    /** @return array<string, mixed>|null one row, as the list shows it (null = not visible to $context) */
    public function one(WorkspaceContext $context, string $id): ?array
    {
        $row = $this->db->table('api_tokens')->where('id', $id)->first();
        if ($row === null || (! self::seesAll($context) && $row->owner_sub !== $context->sub)) {
            return null;
        }

        return $this->present($context, [$row])[0];
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(WorkspaceContext $context, array $rows): array
    {
        $subs = [];
        foreach ($rows as $row) {
            $subs[] = (string) $row->owner_sub;
            if (is_string($row->revoked_by) && $row->revoked_by !== 'system') {
                $subs[] = $row->revoked_by;
            }
        }
        $names = $subs === [] ? [] : $this->names->of(array_values(array_unique($subs)));
        $now = now();

        return array_map(function (object $row) use ($context, $names, $now): array {
            $status = $row->revoked_at !== null ? 'revoked' : ($now->greaterThanOrEqualTo($row->expires_at) ? 'expired' : 'active');
            $scopes = json_decode((string) $row->scopes, true);
            $mine = $row->owner_sub === $context->sub;

            return [
                'id' => trim((string) $row->id),
                'name' => (string) $row->name,
                'prefix' => (string) $row->prefix,
                'scope' => is_array($scopes) && in_array('write', $scopes, true) ? 'write' : 'read',
                'status' => $status,
                'created_at' => self::iso($row->created_at),
                'expires_at' => self::iso($row->expires_at),
                'last_used_at' => self::iso($row->last_used_at),
                'revoked_at' => self::iso($row->revoked_at),
                'revoked_by' => $row->revoked_by === null ? null : [
                    'system' => $row->revoked_by === 'system',
                    'name' => $row->revoked_by === 'system' ? null : ($names[$row->revoked_by] ?? null),
                ],
                'owner' => ['sub' => (string) $row->owner_sub, 'name' => $names[$row->owner_sub] ?? null],
                'mine' => $mine,
                'can_revoke' => $status === 'active' && ($mine || self::seesAll($context)),
            ];
        }, $rows);
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse((string) $value)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
