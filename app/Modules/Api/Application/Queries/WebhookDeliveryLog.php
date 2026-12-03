<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Settings · Webhooks · Delivery log (Figma 174:27662, dev note 4): one endpoint's deliveries, newest
 * first, cursor-paged; "Failed" = failed or still retrying. Never the payload or a response body —
 * whether the payload is still kept (7 days) decides if it can be sent again.
 */
final class WebhookDeliveryLog
{
    public const PER_PAGE = 50;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return array{items: list<array<string, mixed>>, failed: int, next_cursor: string|null} */
    public function page(string $endpointId, string $filter, ?string $cursor): array
    {
        $failing = ['failed', 'retrying'];
        $rows = $this->db->table('webhook_deliveries')->where('endpoint_id', $endpointId)
            ->when($filter === 'failed', fn ($q) => $q->whereIn('status', $failing))
            ->when(is_string($cursor) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $cursor) === 1, fn ($q) => $q->where('id', '<', $cursor))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1)
            ->get(['id', 'event_type', 'status', 'attempts', 'response_code', 'duration_ms', 'error_code', 'next_attempt_at', 'last_attempt_at', 'created_at', 'updated_at'])
            ->all();
        $more = count($rows) > self::PER_PAGE;
        $rows = array_slice($rows, 0, self::PER_PAGE);
        $kept = $this->db->table('webhook_deliveries')->whereIn('id', array_map(fn (object $r): string => (string) $r->id, $rows))
            ->whereNotNull('payload')->pluck('id')->map(fn ($id): string => trim((string) $id))->flip()->all();

        return [
            'items' => array_map(fn (object $r): array => [
                'id' => (string) $r->id,
                'delivery_id' => 'dlv_'.$r->id,
                'event_type' => (string) $r->event_type,
                'status' => (string) $r->status,
                'attempts' => (int) $r->attempts,
                'max_attempts' => 8,
                'response_code' => $r->response_code === null ? null : (int) $r->response_code,
                'duration_ms' => $r->duration_ms === null ? null : (int) $r->duration_ms,
                'error_code' => $r->error_code === null ? null : (string) $r->error_code,
                'next_attempt_at' => self::iso($r->next_attempt_at),
                'last_attempt_at' => self::iso($r->last_attempt_at),
                'created_at' => self::iso($r->created_at),
                'payload_kept' => isset($kept[trim((string) $r->id)]),
            ], $rows),
            'failed' => $this->db->table('webhook_deliveries')->where('endpoint_id', $endpointId)->whereIn('status', $failing)->count(),
            'next_cursor' => $more && $rows !== [] ? (string) end($rows)->id : null,
        ];
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->utc()->toIso8601ZuluString();
    }
}
