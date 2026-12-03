<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Queries;

use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Projects\Application\Queries\ProjectNames;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Settings · Webhooks (Figma 174:27363, dev note 1): the workspace's endpoints with their state and last
 * delivery. Owners and admins only (the caller checks). Never the secret — its prefix only. Runs inside
 * the workspace scope.
 */
final class WebhookEndpointList
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProjectNames $projects,
        private readonly ProfileNames $names,
    ) {}

    /** @return list<array<string, mixed>> */
    public function all(string $workspaceId): array
    {
        $rows = $this->db->table('webhook_endpoints')->where('workspace_id', $workspaceId)->whereNull('deleted_at')
            ->orderBy('created_at')->orderBy('id')->get()->all();

        return $this->present($rows);
    }

    /** @return array<string, mixed>|null */
    public function one(string $endpointId): ?array
    {
        $row = $this->db->table('webhook_endpoints')->where('id', $endpointId)->whereNull('deleted_at')->first();

        return $row === null ? null : $this->present([$row])[0];
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn (object $r): string => (string) $r->id, $rows);
        $last = [];
        foreach ($this->db->select(
            'select distinct on (endpoint_id) endpoint_id, status, response_code, attempts, error_code, coalesce(last_attempt_at, created_at) as at
             from webhook_deliveries where endpoint_id = any(?::char(26)[]) order by endpoint_id, id desc',
            ['{'.implode(',', $ids).'}'],
        ) as $d) {
            $last[trim((string) $d->endpoint_id)] = [
                'status' => (string) $d->status,
                'response_code' => $d->response_code === null ? null : (int) $d->response_code,
                'attempts' => (int) $d->attempts,
                'error_code' => $d->error_code === null ? null : (string) $d->error_code,
                'at' => self::iso($d->at),
            ];
        }
        $projectIds = array_values(array_unique(array_filter(array_map(fn (object $r): ?string => $r->project_id === null ? null : trim((string) $r->project_id), $rows))));
        $projects = $this->projects->of($projectIds, [])['projects'];
        $creators = array_values(array_unique(array_filter(array_map(fn (object $r): ?string => is_string($r->created_by) ? $r->created_by : null, $rows))));
        $people = $this->names->of($creators);

        return array_map(function (object $r) use ($last, $projects, $people): array {
            $id = (string) $r->id;
            $project = $r->project_id === null ? null : trim((string) $r->project_id);
            $previousLive = $r->previous_until !== null && CarbonImmutable::parse((string) $r->previous_until)->isFuture();

            return [
                'id' => $id,
                'url' => (string) $r->url,
                'events' => array_values(array_map('strval', (array) json_decode((string) $r->events, true))),
                'project' => $project === null ? null : ['id' => $project, 'name' => $projects[$project]['name'] ?? ''],
                'status' => $r->disabled_at !== null || ! $r->active ? 'disabled' : ($r->failing_since !== null ? 'failing' : 'active'),
                'active' => (bool) $r->active,
                'disabled_reason' => $r->disabled_reason === null ? null : (string) $r->disabled_reason,
                'disabled_at' => self::iso($r->disabled_at),
                'failing_since' => self::iso($r->failing_since),
                'secret_prefix' => (string) $r->secret_prefix,
                'previous_secret_until' => $previousLive ? self::iso($r->previous_until) : null,
                'created_by' => is_string($r->created_by) ? ['sub' => $r->created_by, 'name' => $people[$r->created_by] ?? ''] : null,
                'last_delivery' => $last[$id] ?? null,
                'version' => (int) $r->version,
                'created_at' => self::iso($r->created_at),
            ];
        }, $rows);
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->utc()->toIso8601ZuluString();
    }
}
