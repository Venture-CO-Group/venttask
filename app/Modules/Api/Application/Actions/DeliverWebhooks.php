<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Api\Application\Jobs\SendWebhookDelivery;
use App\Modules\Api\Domain\TransportResult;
use App\Modules\Api\Domain\WebhookEvents;
use App\Modules\Api\Domain\WebhookSecret;
use App\Modules\Api\Domain\WebhookSignature;
use App\Modules\Api\Infrastructure\SafeHttpClient;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\SealRefused;
use App\Modules\Platform\Domain\Secret;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Application\Queries\TaskPayload;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ADR-0021 delivery, at least once:
 *  - enqueue: one webhook_deliveries row per (endpoint, event) — the unique pair keeps an event from
 *    being queued twice for an endpoint — with the body built now, with the creator's live rights;
 *  - attempt: claims the row (a short lease, so two workers never send it at once and no transaction
 *    is held over the network), signs it afresh (new t, both secrets during a rotation), sends it through
 *    SafeHttpClient (the egress rule again, IP pinned), and records the answer. 2xx = done for good;
 *    anything else is retried with backoff up to 8 attempts in about a day. 3 days of failures in a
 *    row switch the endpoint off.
 */
final class DeliverWebhooks
{
    public const MAX_ATTEMPTS = 8;

    /** Seconds to wait after attempt n (1–7), ±10 % jitter: about 22 hours in all. */
    public const BACKOFF = [60, 300, 900, 3600, 10800, 21600, 43200];

    public const FAILING_DAYS = 3;

    /** How long a claimed row stays out of other workers' reach while it is being sent. */
    private const LEASE_SECONDS = 120;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly WorkspaceScope $scope,
        private readonly SecretSealer $sealer,
        private readonly SafeHttpClient $http,
        private readonly WebhookEndpointGuard $guard,
        private readonly TaskPayload $tasks,
        private readonly ProjectAccess $projects,
    ) {}

    /**
     * Queues $type for every live endpoint of the workspace that subscribed to it (and whose project
     * filter, if any, is among $projectIds; a filtered endpoint never gets an event without a project).
     * $data builds the event's data with the creator's rights — null: they may not see it, it is skipped.
     * Call inside the workspace's scope.
     *
     * @param  list<string>  $projectIds
     * @param  Closure(WorkspaceContext): (array<string, mixed>|null)  $data
     * @return int deliveries queued
     */
    public function enqueue(string $workspaceId, string $eventId, string $type, array $projectIds, Closure $data, ?string $occurredAt = null): int
    {
        $workspace = $this->db->table('workspaces')->where('id', $workspaceId)->first(['id', 'slug', 'deleted_at']);
        if ($workspace === null || $workspace->deleted_at !== null) {
            return 0;
        }
        $endpoints = $this->db->table('webhook_endpoints')->where('workspace_id', $workspaceId)
            ->where('active', true)->whereNull('disabled_at')->whereNull('deleted_at')
            ->whereRaw('events @> ?::jsonb', [json_encode([$type], JSON_THROW_ON_ERROR)])
            ->where(fn ($q) => $projectIds === [] ? $q->whereNull('project_id') : $q->whereNull('project_id')->orWhereIn('project_id', $projectIds))
            ->orderBy('id')->get()->all();
        $queued = [];
        foreach ($endpoints as $endpoint) {
            $role = $this->guard->creatorRole($endpoint);
            if ($role === null) {
                $this->guard->disable($endpoint, is_string($endpoint->created_by) ? 'creator_lost_access' : 'creator_erased');

                continue;
            }
            $payload = $data(WorkspaceContext::scoped((string) $endpoint->created_by, $workspaceId, $role));
            if ($payload === null) {
                continue; // the creator cannot see it (rule 2)
            }
            $id = (string) Str::ulid();
            $body = json_encode([
                'id' => $eventId,
                'type' => $type,
                // When it happened (the outbox row), not when it was queued: receivers order by it.
                'created_at' => $occurredAt ?? now()->utc()->toIso8601ZuluString(),
                'workspace' => ['id' => $workspaceId, 'slug' => (string) $workspace->slug],
                'data' => $payload,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $inserted = $this->db->table('webhook_deliveries')->insertOrIgnore([
                'id' => $id, 'workspace_id' => $workspaceId, 'endpoint_id' => (string) $endpoint->id, 'event_id' => $eventId,
                'event_type' => $type, 'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'payload' => $body, 'built_for' => (string) $endpoint->created_by,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted > 0) {
                $queued[] = $id;
            }
        }
        $this->sendSoon($workspaceId, $queued);

        return count($queued);
    }

    /**
     * Sends a delivery right after this transaction commits (the dispatcher catches anything missed).
     *
     * @param  list<string>  $deliveryIds
     */
    public function sendSoon(string $workspaceId, array $deliveryIds): void
    {
        if ($deliveryIds === [] || ! $this->http->available()) {
            return;
        }
        $dispatch = function () use ($workspaceId, $deliveryIds): void {
            foreach ($deliveryIds as $id) {
                SendWebhookDelivery::dispatch($workspaceId, $id);
            }
        };
        $this->db instanceof Connection ? $this->db->afterCommit($dispatch) : $dispatch();
    }

    /** One attempt of one delivery (the `webhooks` queue). Safe to call twice: the claim decides. */
    public function attempt(string $workspaceId, string $deliveryId): ?TransportResult
    {
        if (! $this->http->available()) {
            return null; // WEBHOOKS_LIVE off: nothing leaves, nothing is counted
        }
        $context = WorkspaceContext::scoped(WebhookEndpointGuard::ACTOR, $workspaceId, 'owner');
        $claim = $this->scope->run($context, function () use ($workspaceId, $deliveryId): ?array {
            $delivery = $this->db->table('webhook_deliveries')->where('id', $deliveryId)
                ->whereIn('status', ['pending', 'retrying'])->where('next_attempt_at', '<=', now())
                ->where(fn ($q) => $q->whereNull('leased_until')->orWhere('leased_until', '<', now()))
                ->lock('for update skip locked')->first();
            if ($delivery === null || $delivery->payload === null) {
                return null;
            }
            $endpoint = $this->db->table('webhook_endpoints')->where('id', $delivery->endpoint_id)->first();
            $deleted = $this->db->table('workspaces')->where('id', $workspaceId)->value('deleted_at');
            // A test ping also reaches a switched-off endpoint (Figma: "Send test ping" on the disabled card).
            $ping = $delivery->event_type === WebhookEvents::PING;
            if ($endpoint === null || $endpoint->deleted_at !== null || $deleted !== null || (! $ping && (! $endpoint->active || $endpoint->disabled_at !== null))) {
                return null; // waits: an endpoint turned back on picks it up again
            }
            if ($this->guard->creatorRole($endpoint) === null) {
                $this->guard->disable($endpoint, is_string($endpoint->created_by) ? 'creator_lost_access' : 'creator_erased');
                if ($ping) {
                    $this->db->table('webhook_deliveries')->where('id', $deliveryId)->update(['status' => 'failed', 'next_attempt_at' => null, 'payload' => null, 'error_code' => 'creator_lost_access', 'updated_at' => now()]);
                }

                return null;
            }
            if ($delivery->built_for !== $endpoint->created_by) {
                // Built with someone else's rights (the endpoint changed hands since): never sent (security review B1).
                $this->db->table('webhook_deliveries')->where('id', $deliveryId)->update(['status' => 'failed', 'next_attempt_at' => null, 'payload' => null, 'error_code' => 'owner_changed', 'updated_at' => now()]);

                return null;
            }
            if ($this->closeIfSubjectGone($endpoint, $delivery)) {
                return null;
            }
            $this->db->table('webhook_deliveries')->where('id', $deliveryId)->update(['leased_until' => now()->addSeconds(self::LEASE_SECONDS)]);

            return ['delivery' => $delivery, 'endpoint' => $endpoint];
        });
        if ($claim === null) {
            return null;
        }
        $terminal = false;
        try {
            $result = $this->send($claim['endpoint'], (string) $claim['delivery']->event_type, $deliveryId, (string) $claim['delivery']->payload);
        } catch (SealRefused) {
            // The KEK that sealed the secret is gone (before a rewrap): nothing can be signed. Closed, not looped; ids only in the log.
            $result = TransportResult::failed('secret_unavailable');
            $terminal = true;
            Log::error('webhook_secret_unavailable', ['event' => 'webhook_secret_unavailable', 'workspace_id' => $workspaceId, 'endpoint_id' => (string) $claim['endpoint']->id, 'delivery_id' => $deliveryId]);
        }
        $this->scope->run($context, fn () => $this->record($claim['endpoint'], $claim['delivery'], $result, $terminal));

        return $result;
    }

    /**
     * Rule 2 at send time: a body is frozen when it is queued, but the creator's view is not. If they can no
     * longer see the task / project it is about (taken out of a private project, the task moved away…), the
     * body is emptied and the delivery closed as `subject_not_visible` — before any attempt and on a Resend.
     * Pings and member.joined carry no such subject. Call inside the workspace's scope.
     *
     * @return bool whether the delivery was closed
     */
    public function closeIfSubjectGone(object $endpoint, object $delivery): bool
    {
        $role = $this->guard->creatorRole($endpoint);
        if ($role === null || $delivery->payload === null) {
            return false; // no creator: the attempt's own check handles it
        }
        $body = json_decode((string) $delivery->payload, true);
        $data = is_array($body) && is_array($body['data'] ?? null) ? $body['data'] : [];
        $creator = WorkspaceContext::scoped((string) $endpoint->created_by, (string) $endpoint->workspace_id, $role);
        $type = (string) $delivery->event_type;
        $taskId = match (true) {
            str_starts_with($type, 'task.') => $data['id'] ?? null,
            $type === 'comment.created' => $data['task_id'] ?? null,
            default => null,
        };
        $projectId = str_starts_with($type, 'project.') ? ($data['id'] ?? null) : null;
        $visible = match (true) {
            is_string($taskId) => $this->tasks->visibleEvenTrashed($creator, $taskId),
            is_string($projectId) => $this->projects->roleFor($creator, $projectId, withTrashed: true, ignoreArchive: true) !== null,
            default => true,
        };
        // Partial sight: a body also names the projects the task sits in (name, section); every one must be visible.
        if ($visible) {
            $named = array_values(array_unique(array_filter([
                ...array_map(fn ($p): mixed => is_array($p) ? ($p['project_id'] ?? null) : null, is_array($data['projects'] ?? null) ? $data['projects'] : []),
                $projectId,
            ], 'is_string')));
            $visible = $named === [] || count($this->projects->visibleIds($creator, $named)) === count($named);
        }
        if ($visible) {
            return false;
        }
        $this->db->table('webhook_deliveries')->where('id', $delivery->id)->update(['status' => 'failed', 'next_attempt_at' => null, 'leased_until' => null, 'payload' => null, 'error_code' => 'subject_not_visible', 'updated_at' => now()]);

        return true;
    }

    /** Signs and sends one body to an endpoint row (deliveries and the test ping). */
    public function send(object $endpoint, string $type, string $deliveryId, string $body): TransportResult
    {
        $workspaceId = (string) $endpoint->workspace_id;
        $aad = WebhookSecret::aad($workspaceId, (string) $endpoint->id);
        $secrets = [$this->sealer->open((string) $endpoint->secret_sealed, $aad)];
        if ($endpoint->previous_secret_sealed !== null && $endpoint->previous_until !== null && CarbonImmutable::parse((string) $endpoint->previous_until)->isFuture()) {
            try {
                $secrets[] = $this->sealer->open((string) $endpoint->previous_secret_sealed, $aad);
            } catch (SealRefused) {
                // The previous secret is optional (a rotation's grace): the current one still signs. Ids only.
                Log::warning('webhook_previous_secret_unavailable', ['event' => 'webhook_previous_secret_unavailable', 'workspace_id' => $workspaceId, 'endpoint_id' => (string) $endpoint->id]);
            }
        }

        return $this->http->post((string) $endpoint->url, self::headers($type, $deliveryId, $body, $secrets), $body);
    }

    /**
     * @param  non-empty-list<Secret>  $secrets
     * @return array<string, string>
     */
    public static function headers(string $type, string $deliveryId, string $body, array $secrets, ?int $now = null): array
    {
        return [
            'Content-Type' => 'application/json',
            'User-Agent' => 'ventTask-Webhooks/1.0',
            'X-VentTask-Event' => $type,
            'X-VentTask-Delivery' => 'dlv_'.$deliveryId,
            'X-VentTask-Signature' => WebhookSignature::header($now ?? time(), $body, $secrets),
        ];
    }

    private function record(object $endpoint, object $delivery, TransportResult $result, bool $terminal = false): void
    {
        $attempts = (int) $delivery->attempts + 1;
        $base = ['attempts' => $attempts, 'last_attempt_at' => now(), 'leased_until' => null, 'response_code' => $result->status, 'duration_ms' => $result->durationMs, 'error_code' => $result->ok() ? null : ($result->error ?? 'http_'.$result->status), 'updated_at' => now()];
        // Compare-and-set on the attempt count: a resend that started the count over meanwhile is not overwritten.
        $row = fn () => $this->db->table('webhook_deliveries')->where('id', $delivery->id)->where('attempts', (int) $delivery->attempts);
        $ping = $delivery->event_type === WebhookEvents::PING;
        if ($ping) {
            // A test ping is tried once, and says nothing about the endpoint's failing streak.
            $row()->update([...$base, 'status' => $result->ok() ? 'succeeded' : 'failed', 'next_attempt_at' => null, 'error_code' => $result->ok() ? null : $base['error_code']]);

            return;
        }
        if ($result->ok()) {
            $row()->update([...$base, 'status' => 'succeeded', 'next_attempt_at' => null, 'error_code' => null]);
            $this->db->table('webhook_endpoints')->where('id', $endpoint->id)->whereNotNull('failing_since')->update(['failing_since' => null, 'updated_at' => now()]);

            return;
        }
        $last = $terminal || $attempts >= self::MAX_ATTEMPTS;
        $wait = (int) round(self::BACKOFF[min($attempts, count(self::BACKOFF)) - 1] * (0.9 + random_int(0, 200) / 1000));
        $row()->update([
            ...$base, 'status' => $last ? 'failed' : 'retrying', 'next_attempt_at' => $last ? null : now()->addSeconds($wait),
        ]);
        Log::info('webhook_delivery_failed', ['event' => 'webhook_delivery_failed', 'workspace_id' => (string) $endpoint->workspace_id, 'endpoint_id' => (string) $endpoint->id, 'delivery_id' => (string) $delivery->id, 'attempts' => $attempts, 'status' => $result->status, 'error' => $result->error]);
        // "3 days of failures in a row": a streak broken by a quiet day (no attempt in the 24 h before
        // this one) starts again, so one stray error after a long silence does not switch it off.
        $recent = $this->db->table('webhook_deliveries')->where('endpoint_id', $endpoint->id)->where('id', '!=', $delivery->id)
            ->where('last_attempt_at', '>=', now()->subDay())->exists();
        $this->db->table('webhook_endpoints')->where('id', $endpoint->id)
            ->when($recent, fn ($q) => $q->whereNull('failing_since'))
            ->update(['failing_since' => now(), 'updated_at' => now()]);
        $this->disableIfFailing((string) $endpoint->id);
    }

    /** 3 days of failures in a row (no success since failing_since) → off, and the creator hears it. */
    public function disableIfFailing(string $endpointId): void
    {
        $endpoint = $this->db->table('webhook_endpoints')->where('id', $endpointId)->whereNull('disabled_at')
            ->where('failing_since', '<=', now()->subDays(self::FAILING_DAYS))->first();
        if ($endpoint !== null) {
            $this->guard->disable($endpoint, 'failing');
        }
    }
}
