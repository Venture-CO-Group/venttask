<?php

declare(strict_types=1);

namespace App\Modules\Api\Application\Actions;

use App\Modules\Api\Application\Queries\WebhookEndpointList;
use App\Modules\Api\Domain\WebhookEvents;
use App\Modules\Api\Domain\WebhookRefused;
use App\Modules\Api\Domain\WebhookSecret;
use App\Modules\Api\Infrastructure\SafeHttpClient;
use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Settings · Webhooks (ADR-0021, Figma 167:26626): owners and admins manage the workspace's endpoints;
 * for anyone else every endpoint and action is 404 (the ADR's permission). Rule 10: when the plan does
 * not include webhooks (fails open until billing exists) nothing is removed — no new endpoint, no edit.
 *
 * Whose rights a payload carries: the endpoint's creator's. So when another admin changes where it
 * sends (URL), what (events) or from which project, or turns it back on, the endpoint becomes theirs —
 * nobody can point someone else's view of the workspace at a URL of their own.
 */
final class ManageWebhookEndpoints
{
    /** Endpoints per workspace. */
    public const MAX_ENDPOINTS = 20;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly SafeHttpClient $http,
        private readonly SecretSealer $sealer,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undo,
        private readonly Billing $billing,
        private readonly ProjectAccess $projects,
        private readonly WebhookEndpointList $list,
        private readonly DeliverWebhooks $deliver,
    ) {}

    public static function canManage(WorkspaceContext $context): bool
    {
        return in_array($context->role, ['owner', 'admin'], true);
    }

    /** 404 for anyone who is not an owner or admin (ADR-0021). */
    public function authorize(WorkspaceContext $context): void
    {
        if (! self::canManage($context)) {
            throw new ResourceNotFound;
        }
    }

    public function entitled(WorkspaceContext $context): bool
    {
        // Fails open until billing exists (owner decision 2026-12-01): the default entitlements say yes.
        return $this->billing->entitlementsFor((string) $context->workspaceId)->enabled('webhooks.enabled');
    }

    /**
     * @param  array{url: string, events: list<string>, project_id: string|null}  $input
     * @return array{endpoint: array<string, mixed>, secret: string}
     */
    public function create(WorkspaceContext $context, array $input): array
    {
        $this->authorize($context);
        $this->requireEntitled($context);
        $workspaceId = (string) $context->workspaceId;
        // One writer at a time per workspace: two saves cannot both be the 21st.
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:webhooks:'.$workspaceId]);
        if ($this->db->table('webhook_endpoints')->where('workspace_id', $workspaceId)->whereNull('deleted_at')->count() >= self::MAX_ENDPOINTS) {
            throw WebhookRefused::tooMany(self::MAX_ENDPOINTS);
        }
        $fields = $this->fields($context, $input);
        $id = (string) Str::ulid();
        $secret = WebhookSecret::generate();
        $this->db->table('webhook_endpoints')->insert([
            'id' => $id, 'workspace_id' => $workspaceId, 'created_by' => $context->sub,
            'url' => $fields['url'], 'events' => json_encode($fields['events'], JSON_THROW_ON_ERROR), 'project_id' => $fields['project_id'],
            'secret_sealed' => $this->sealer->seal($secret['secret'], WebhookSecret::aad($workspaceId, $id)), 'secret_prefix' => $secret['prefix'],
            'active' => true, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record('webhook.created', $workspaceId, 'webhook_endpoint', $id, null, ['events' => $fields['events'], 'project_id' => $fields['project_id']], $context->sub);

        return ['endpoint' => $this->view($id), 'secret' => $secret['secret']->reveal()];
    }

    /**
     * @param  array{url?: string, events?: list<string>, project_id?: string|null}  $changes
     * @return array<string, mixed>
     */
    public function update(WorkspaceContext $context, string $endpointId, int $version, array $changes): array
    {
        $endpoint = $this->find($context, $endpointId);
        $this->requireEntitled($context);
        $this->requireVersion($endpoint, $version);
        $fields = $this->fields($context, [
            'url' => array_key_exists('url', $changes) ? (string) $changes['url'] : (string) $endpoint->url,
            'events' => array_key_exists('events', $changes) ? $changes['events'] : (array) json_decode((string) $endpoint->events, true),
            'project_id' => array_key_exists('project_id', $changes) ? $changes['project_id'] : ($endpoint->project_id === null ? null : trim((string) $endpoint->project_id)),
        ]);
        $update = ['url' => $fields['url'], 'events' => json_encode($fields['events'], JSON_THROW_ON_ERROR), 'project_id' => $fields['project_id'], 'version' => (int) $endpoint->version + 1, 'updated_at' => now()];
        if ($endpoint->created_by !== $context->sub) {
            $update['created_by'] = $context->sub; // see the class comment
        }
        $this->db->table('webhook_endpoints')->where('id', $endpointId)->update($update);
        $this->audit->record('webhook.updated', (string) $context->workspaceId, 'webhook_endpoint', $endpointId,
            ['events' => json_decode((string) $endpoint->events, true), 'project_id' => $endpoint->project_id, 'url_changed' => false, 'created_by' => $endpoint->created_by],
            ['events' => $fields['events'], 'project_id' => $fields['project_id'], 'url_changed' => $fields['url'] !== $endpoint->url, 'created_by' => $update['created_by'] ?? $endpoint->created_by], $context->sub);

        return $this->view($endpointId);
    }

    /**
     * Off by hand, or back on (also after an automatic switch-off): the failure streak starts again.
     *
     * @return array<string, mixed>
     */
    public function setActive(WorkspaceContext $context, string $endpointId, int $version, bool $active): array
    {
        $endpoint = $this->find($context, $endpointId);
        $this->requireVersion($endpoint, $version);
        $update = ['active' => $active, 'version' => (int) $endpoint->version + 1, 'updated_at' => now()];
        if ($active) {
            $this->requireEntitled($context);
            $update += ['disabled_at' => null, 'disabled_reason' => null, 'failing_since' => null];
            if ($endpoint->created_by !== $context->sub) {
                $update['created_by'] = $context->sub; // the one who turns it on answers for what it sends
            }
        }
        $this->db->table('webhook_endpoints')->where('id', $endpointId)->update($update);
        $this->audit->record($active ? 'webhook.enabled' : 'webhook.paused', (string) $context->workspaceId, 'webhook_endpoint', $endpointId, null, ['created_by' => $update['created_by'] ?? $endpoint->created_by], $context->sub);
        if ($active) {
            // What waited while it was off goes now (its own schedule decides when).
            $due = $this->db->table('webhook_deliveries')->where('endpoint_id', $endpointId)->whereIn('status', ['pending', 'retrying'])
                ->where('next_attempt_at', '<=', now())->orderBy('id')->limit(200)->pluck('id')->map(fn ($id): string => (string) $id)->all();
            $this->deliver->sendSoon((string) $context->workspaceId, $due);
        }

        return $this->view($endpointId);
    }

    /** @return array{endpoint: array<string, mixed>, secret: string} the new secret, shown once */
    public function rotate(WorkspaceContext $context, string $endpointId): array
    {
        $endpoint = $this->find($context, $endpointId);
        $this->requireEntitled($context);
        $workspaceId = (string) $context->workspaceId;
        $secret = WebhookSecret::generate();
        // The old secret signs alongside the new one for 24 hours; a second rotation drops the oldest.
        $this->db->table('webhook_endpoints')->where('id', $endpointId)->update([
            'previous_secret_sealed' => $endpoint->secret_sealed, 'previous_until' => now()->addDay(),
            'secret_sealed' => $this->sealer->seal($secret['secret'], WebhookSecret::aad($workspaceId, $endpointId)), 'secret_prefix' => $secret['prefix'],
            'version' => (int) $endpoint->version + 1, 'updated_at' => now(),
        ]);
        $this->audit->record('webhook.secret_rotated', $workspaceId, 'webhook_endpoint', $endpointId, null, ['previous_until' => now()->addDay()->toIso8601ZuluString()], $context->sub);

        return ['endpoint' => $this->view($endpointId), 'secret' => $secret['secret']->reveal()];
    }

    /** Deleted with an Undo (rule 4): kept, out of sight, until webhooks:prune removes it a day later. */
    public function delete(WorkspaceContext $context, string $endpointId): IssuedUndo
    {
        $endpoint = $this->find($context, $endpointId);
        $this->db->table('webhook_endpoints')->where('id', $endpointId)->update(['deleted_at' => now(), 'deleted_by' => $context->sub, 'version' => (int) $endpoint->version + 1, 'updated_at' => now()]);
        $this->audit->record('webhook.deleted', (string) $context->workspaceId, 'webhook_endpoint', $endpointId, null, null, $context->sub);

        return $this->undo->issue(RestoreWebhookEndpoint::class, ['endpoint_id' => $endpointId]);
    }

    public function restore(WorkspaceContext $context, string $endpointId): void
    {
        $this->authorize($context);
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ['venttask:webhooks:'.$context->workspaceId]);
        if ($this->db->table('webhook_endpoints')->where('workspace_id', $context->workspaceId)->whereNull('deleted_at')->count() >= self::MAX_ENDPOINTS) {
            throw WebhookRefused::tooMany(self::MAX_ENDPOINTS);
        }
        $restored = $this->db->table('webhook_endpoints')->where('id', $endpointId)->whereNotNull('deleted_at')
            ->update(['deleted_at' => null, 'deleted_by' => null, 'version' => $this->db->raw('version + 1'), 'updated_at' => now()]);
        if ($restored === 0) {
            throw new ResourceNotFound;
        }
        $this->audit->record('webhook.restored', (string) $context->workspaceId, 'webhook_endpoint', $endpointId, null, null, $context->sub);
    }

    /**
     * "Send test ping": a signed `ping` queued like any delivery on the `webhooks` queue — so it leaves only
     * from the firewalled webhooks worker (ADR-0021, the egress isolation). Tried once; its result shows in
     * the delivery log. Also on a switched-off endpoint.
     *
     * @return array{id: string, delivery_id: string, status: string}
     */
    public function ping(WorkspaceContext $context, string $endpointId): array
    {
        $endpoint = $this->find($context, $endpointId, lock: false);
        $workspaceId = (string) $context->workspaceId;
        $eventId = (string) Str::ulid();
        $id = (string) Str::ulid();
        $slug = $this->db->table('workspaces')->where('id', $workspaceId)->value('slug');
        $body = json_encode([
            'id' => $eventId, 'type' => WebhookEvents::PING, 'created_at' => now()->utc()->toIso8601ZuluString(),
            'workspace' => ['id' => $workspaceId, 'slug' => (string) $slug],
            'data' => ['endpoint_id' => $endpointId],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->db->table('webhook_deliveries')->insert([
            'id' => $id, 'workspace_id' => $workspaceId, 'endpoint_id' => $endpointId, 'event_id' => $eventId, 'event_type' => WebhookEvents::PING,
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'payload' => $body, 'built_for' => $endpoint->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record('webhook.pinged', $workspaceId, 'webhook_endpoint', $endpointId, null, ['delivery_id' => $id], $context->sub);
        $this->deliver->sendSoon($workspaceId, [$id]);

        return ['id' => $id, 'delivery_id' => 'dlv_'.$id, 'status' => 'pending'];
    }

    /**
     * "Retry now" (a delivery still on its schedule: its next attempt is now) and "Resend" (a delivered
     * or given-up one: the same body and delivery id again, the attempts start over — the receiver
     * deduplicates on X-VentTask-Delivery). Only while its payload is kept (7 days).
     *
     * @return array<string, mixed> the delivery's new state
     */
    public function retry(WorkspaceContext $context, string $endpointId, string $deliveryId): array
    {
        $endpoint = $this->find($context, $endpointId);
        $delivery = $this->db->table('webhook_deliveries')->where('id', $deliveryId)->where('endpoint_id', $endpointId)->lockForUpdate()->first();
        if ($delivery === null) {
            throw new ResourceNotFound;
        }
        if ($delivery->payload === null) {
            throw WebhookRefused::payloadGone();
        }
        if ($delivery->built_for !== $endpoint->created_by) {
            // Built with the rights of whoever owned the endpoint then (security review B1): never resent to the new owner's URL.
            throw WebhookRefused::ownerChanged();
        }
        if ($this->deliver->closeIfSubjectGone($endpoint, $delivery)) {
            // The creator no longer sees what the body is about (rule 2): emptied and closed, never resent.
            $this->audit->record('webhook.delivery_retried', (string) $context->workspaceId, 'webhook_delivery', $deliveryId, ['status' => $delivery->status], ['status' => 'failed', 'error_code' => 'subject_not_visible'], $context->sub);

            return ['id' => $deliveryId, 'status' => 'failed', 'attempts' => (int) $delivery->attempts];
        }
        $update = in_array($delivery->status, ['pending', 'retrying'], true)
            ? ['next_attempt_at' => now(), 'updated_at' => now()]
            : ['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'error_code' => null, 'updated_at' => now()];
        $this->db->table('webhook_deliveries')->where('id', $deliveryId)->update($update);
        $this->audit->record('webhook.delivery_retried', (string) $context->workspaceId, 'webhook_delivery', $deliveryId, ['status' => $delivery->status], null, $context->sub);
        $this->deliver->sendSoon((string) $context->workspaceId, [$deliveryId]);

        return ['id' => $deliveryId, 'status' => $update['status'] ?? (string) $delivery->status, 'attempts' => (int) ($update['attempts'] ?? $delivery->attempts)];
    }

    /** @return array<string, mixed> */
    public function view(string $endpointId): array
    {
        return $this->list->one($endpointId) ?? throw new ResourceNotFound;
    }

    /** The live (not deleted) endpoint, locked; 404 for a non-admin or an unknown id. */
    public function find(WorkspaceContext $context, string $endpointId, bool $lock = true): object
    {
        $this->authorize($context);
        $endpoint = $this->db->table('webhook_endpoints')->where('id', $endpointId)->whereNull('deleted_at')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($endpoint === null) {
            throw new ResourceNotFound;
        }

        return $endpoint;
    }

    private function requireEntitled(WorkspaceContext $context): void
    {
        if (! $this->entitled($context)) {
            throw WebhookRefused::notInPlan();
        }
    }

    private function requireVersion(object $endpoint, int $version): void
    {
        if ((int) $endpoint->version !== $version) {
            throw new VersionConflict($this->view((string) $endpoint->id), (int) $endpoint->version);
        }
    }

    /**
     * @param  array{url: string, events: mixed, project_id: mixed}  $input
     * @return array{url: string, events: list<string>, project_id: string|null}
     */
    private function fields(WorkspaceContext $context, array $input): array
    {
        $events = WebhookEvents::clean(is_array($input['events']) ? $input['events'] : []);
        if ($events === []) {
            throw ValidationException::withMessages(['events' => 'webhooks.errors.events_required']);
        }
        $project = is_string($input['project_id']) && $input['project_id'] !== '' ? $input['project_id'] : null;
        if ($project !== null && $this->projects->roleFor($context, $project, ignoreArchive: true) === null) {
            throw ValidationException::withMessages(['project_id' => 'webhooks.errors.project_unknown']);
        }
        $url = trim($input['url']);
        $this->http->check($url); // 422 webhook_url_rejected (ADR-0021: on save, and again at every delivery)

        return ['url' => $url, 'events' => $events, 'project_id' => $project];
    }
}
