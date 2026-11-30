<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Queries;

use App\Modules\Accounts\Domain\Contracts\PersonalDataSource;
use Illuminate\Database\ConnectionInterface;

/**
 * M6.8 I1 / I2: the person's calendar feeds and e-mail-to-task addresses for the personal data export
 * — what they chose and when they were used, never the secret itself (no URL, no address, no hash).
 */
final class IntegrationData implements PersonalDataSource
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function section(): string
    {
        return 'integrations';
    }

    public function for(string $sub): array
    {
        return [
            'calendar_feeds' => array_map(fn (object $r): array => [
                'id' => (string) $r->id,
                'project_ids' => array_values(array_filter((array) json_decode((string) $r->project_ids, true), 'is_string')),
                'include_description' => (bool) $r->include_description,
                'created_at' => (string) $r->created_at, 'revoked_at' => $r->revoked_at === null ? null : (string) $r->revoked_at,
                'last_fetched_at' => $r->last_fetched_at === null ? null : (string) $r->last_fetched_at,
            ], $this->db->select('select id, project_ids, include_description, created_at, revoked_at, last_fetched_at from calendar_feeds where sub = ? order by created_at', [$sub])),
            'email_to_task_addresses' => array_map(fn (object $r): array => [
                'id' => (string) $r->id,
                'target_workspace_id' => $r->target_workspace_id === null ? null : trim((string) $r->target_workspace_id),
                'target_project_id' => $r->target_project_id === null ? null : trim((string) $r->target_project_id),
                'created_at' => (string) $r->created_at, 'revoked_at' => $r->revoked_at === null ? null : (string) $r->revoked_at,
                'last_received_at' => $r->last_received_at === null ? null : (string) $r->last_received_at,
            ], $this->db->select('select id, target_workspace_id, target_project_id, created_at, revoked_at, last_received_at from inbound_addresses where sub = ? order by created_at', [$sub])),
        ];
    }
}
