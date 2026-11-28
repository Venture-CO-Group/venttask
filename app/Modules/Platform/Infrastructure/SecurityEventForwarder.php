<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure;

use Venture\SecurityEvents\Actor;
use Venture\SecurityEvents\Catalog\Action;
use Venture\SecurityEvents\Outcome;
use Venture\SecurityEvents\SecurityEvent;
use Venture\SecurityEvents\Target;

/**
 * M5.7 (spec 18): the audit trail's security-relevant lines go on to ventSec, as VSES events in the
 * same transaction (venture-co-group/security-events writes its outbox there; security:flush sends).
 * Only the catalogued `venttask.*` actions; context is ids, role names and counts — taken from the
 * audit row's before / after, never a title, a name or an address.
 */
final class SecurityEventForwarder
{
    /** audit action → VSES action (without the `venttask.` prefix) */
    private const MAP = [
        'workspace.created' => 'workspace.created',
        'membership.added' => 'member.added',
        'membership.role_changed' => 'member.role_changed',
        'member.role_changed' => 'member.role_changed',
        'membership.removed' => 'member.removed',
        'member.ownership_transferred' => 'member.ownership_transferred',
        'invitation.created' => 'invitation.created',
        'invitation.accepted' => 'invitation.accepted',
        'invitation.revoked' => 'invitation.revoked',
        'invite_link.renewed' => 'invite_link.renewed',
        'invite_link.revoked' => 'invite_link.revoked',
        'invite_link.joined' => 'invite_link.joined',
        'project.member_granted' => 'project.member_granted',
        'project.member_removed' => 'project.member_removed',
        'project.deleted' => 'project.deleted',
        'project.restored' => 'project.restored',
        'tasks.deleted' => 'tasks.deleted',
        'trash.purged' => 'trash.purged',
        'import.started' => 'import.started',
        'import.undone' => 'import.undone',
        'import.token_connected' => 'import.token_connected',
        'export.requested' => 'export.requested',
        'export.downloaded' => 'export.downloaded',
        'export.project' => 'export.project',
        'personal_data.exported' => 'personal_data.exported',
        'account.erased' => 'account.erased',
    ];

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function forward(string $action, ?string $subjectType, ?string $subjectId, ?array $before, ?array $after, string $actorSub, ?string $workspaceId): void
    {
        $vses = isset(self::MAP[$action]) ? Action::tryFrom('venttask.'.self::MAP[$action]) : null;
        if ($vses === null) {
            return;
        }
        $event = SecurityEvent::for($vses)
            ->outcome(Outcome::Success)
            ->actor($actorSub === '' || str_starts_with($actorSub, 'system') ? Actor::system() : Actor::user($actorSub))
            ->context(self::context($vses, $before ?? [], $after ?? []));
        $target = $subjectId ?? $workspaceId;
        if ($target !== null && $target !== '') {
            $event->target(Target::of($subjectType ?? 'workspace', trim($target)));
        }
        if (! app()->runningInConsole() && app()->bound('request')) {
            $event->network(request());
        }
        $event->record();
    }

    /**
     * The allow-listed context keys of the action, from the audit row (scalars only).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, scalar>
     */
    private static function context(Action $action, array $before, array $after): array
    {
        $candidates = [
            'role' => $after['role'] ?? null,
            'previous_role' => $before['role'] ?? null,
            'via' => $after['via'] ?? null,
            'reason_code' => $after['reason'] ?? null,
            'count' => $after['count'] ?? $after['tasks'] ?? (isset($after['emails']) && is_array($after['emails']) ? count($after['emails']) : null),
            'domain_restricted' => array_key_exists('allowed_domain', $after) ? $after['allowed_domain'] !== null : null,
            'source_kind' => $after['source'] ?? null,
            'file_count' => $after['files'] ?? null,
            'provider' => $after['provider'] ?? 'asana',
            'scope' => $after['scope'] ?? 'workspace',
            'format' => $after['format'] ?? null,
        ];
        $context = [];
        foreach ($action->allowedContext() as $key) {
            $value = $candidates[$key] ?? null;
            if (is_scalar($value)) {
                $context[$key] = $value;
            }
        }

        return $context;
    }
}
