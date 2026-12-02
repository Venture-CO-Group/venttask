<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Billing\Domain\Contracts\Billing;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Projects\Domain\Events\ProjectMadePrivate;
use App\Modules\Tasks\Application\Queries\PublicBoardLinks;
use App\Modules\Tasks\Domain\BoardLinkRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * M7.9 (ADR-0023; Figma 167:26634, dev notes 1–3): a project's read-only public link — the project
 * admin's (and the workspace owner's / admin's) to turn on, set up, regenerate and turn off.
 *
 * - On: a 32-byte token (base64url, 43 characters), kept as its SHA-256 and an APP_KEY-sealed copy;
 *   never in clear, never logged or audited (the audit names the project and the link row).
 *   Asked again while a link is live, the same link comes back.
 * - Regenerate: the live row is revoked and a new one takes its place (same options) — the old URL
 *   is 404 from this moment; Undo (rule 4) brings it back and drops the new one.
 * - Turn off: the live row is revoked; Undo turns it back on with the same URL. No confirmation
 *   dialog (rule 4: the confirm list is closed).
 * - Options: If-Match on the link's version; 409 with the current state.
 * Not for a private project, not while the workspace's switch is off (422), and — rule 10 — a plan
 * without public links makes no new link (402) while an existing one keeps working.
 * A revoked row stays ten minutes for its Undo and is pruned on the project's next change.
 */
final class ManagePublicBoardLinks
{
    public const PRUNE_AFTER_MINUTES = 10;

    /** Who revokes a link when its project is made private (audit). */
    public const SYSTEM_ACTOR = 'system:board-link';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly PublicBoardLinks $links,
        private readonly AuditLog $audit,
        private readonly UndoTokens $undos,
        private readonly Billing $billing,
    ) {}

    /** @return array{data: array<string, mixed>, created: bool} */
    public function enable(WorkspaceContext $context, string $projectId): array
    {
        $this->links->requireManager($context, $projectId);

        return $this->db->transaction(function () use ($context, $projectId): array {
            $this->lock($projectId);
            $live = $this->links->live($projectId);
            if ($live !== null) {
                $this->refuseUnavailable($context, $projectId);

                return ['data' => $this->links->state($context, $projectId), 'created' => false];
            }
            $this->refuseNew($context, $projectId);
            $id = $this->insert($context, $projectId, PublicBoardLinks::DEFAULT_OPTIONS);
            $this->audit->record('public_board.enabled', $context->workspaceId, 'project', $projectId, null, ['link_id' => $id], $context->sub);

            return ['data' => $this->links->state($context, $projectId), 'created' => true];
        });
    }

    /** @return array{data: array<string, mixed>, undo: IssuedUndo} */
    public function regenerate(WorkspaceContext $context, string $projectId): array
    {
        $this->links->requireManager($context, $projectId);

        return $this->db->transaction(function () use ($context, $projectId): array {
            $this->lock($projectId);
            $live = $this->links->live($projectId) ?? throw new ResourceNotFound;
            $this->refuseNew($context, $projectId);
            $this->revoke((string) $live->id);
            $id = $this->insert($context, $projectId, PublicBoardLinks::options((string) $live->options));
            $this->audit->record('public_board.regenerated', $context->workspaceId, 'project', $projectId, ['link_id' => (string) $live->id], ['link_id' => $id], $context->sub);
            $undo = $this->undos->issue(RestorePublicBoardLink::class, ['project_id' => $projectId, 'restore' => (string) $live->id]);

            return ['data' => $this->links->state($context, $projectId), 'undo' => $undo];
        });
    }

    /**
     * @param  array{show_assignees?: bool, show_due?: bool, show_labels?: bool}  $changes
     * @return array<string, mixed>
     */
    public function update(WorkspaceContext $context, string $projectId, int $version, array $changes): array
    {
        $this->links->requireManager($context, $projectId);

        return $this->db->transaction(function () use ($context, $projectId, $version, $changes): array {
            $this->lock($projectId);
            $live = $this->links->live($projectId) ?? throw new ResourceNotFound;
            if ((int) $live->version !== $version) {
                throw new VersionConflict($this->links->state($context, $projectId), (int) $live->version);
            }
            $before = PublicBoardLinks::options((string) $live->options);
            $after = $before;
            foreach (array_keys(PublicBoardLinks::DEFAULT_OPTIONS) as $key) {
                if (array_key_exists($key, $changes)) {
                    $after[$key] = (bool) $changes[$key];
                }
            }
            $this->db->table('public_board_links')->where('id', $live->id)->update(['options' => json_encode($after, JSON_THROW_ON_ERROR), 'version' => $version + 1, 'updated_at' => now()]);
            $this->audit->record('public_board.options_changed', $context->workspaceId, 'project', $projectId, $before, $after, $context->sub);

            return $this->links->state($context, $projectId);
        });
    }

    /** @return array{data: array<string, mixed>, undo: IssuedUndo} */
    public function disable(WorkspaceContext $context, string $projectId): array
    {
        $this->links->requireManager($context, $projectId);

        return $this->db->transaction(function () use ($context, $projectId): array {
            $this->lock($projectId);
            $live = $this->links->live($projectId) ?? throw new ResourceNotFound;
            $this->revoke((string) $live->id);
            $this->audit->record('public_board.disabled', $context->workspaceId, 'project', $projectId, ['link_id' => (string) $live->id], null, $context->sub);
            $undo = $this->undos->issue(RestorePublicBoardLink::class, ['project_id' => $projectId, 'restore' => (string) $live->id]);

            return ['data' => $this->links->state($context, $projectId), 'undo' => $undo];
        });
    }

    /**
     * Owner decision (2026-12-02): a project made private loses its public link for good — revoked in
     * the same transaction as the change, by the system (no Undo), so it never revives when the project
     * is shared again. Archive and trash keep the link dormant (404 meanwhile, back after restore).
     */
    public function revokeForPrivateProject(ProjectMadePrivate $event): void
    {
        $this->db->transaction(function () use ($event): void {
            $this->lock($event->projectId);
            $live = $this->links->live($event->projectId);
            if ($live === null) {
                return;
            }
            $this->revoke((string) $live->id);
            $this->audit->record('public_board.revoked_private', $event->workspaceId, 'project', $event->projectId, ['link_id' => (string) $live->id], ['made_private_by' => $event->actorSub], self::SYSTEM_ACTOR);
        });
    }

    /** The Undo of a regenerate or a turn-off: the revoked link is live again, whatever is live now goes. */
    public function restore(WorkspaceContext $context, string $projectId, string $linkId): void
    {
        $this->links->requireManager($context, $projectId);
        $this->db->transaction(function () use ($context, $projectId, $linkId): void {
            $this->lock($projectId);
            $row = $this->db->table('public_board_links')->where('id', $linkId)->where('project_id', $projectId)->first(['id']);
            if ($row === null) {
                throw new ResourceNotFound; // pruned since
            }
            $this->db->table('public_board_links')->where('project_id', $projectId)->whereNull('revoked_at')->where('id', '!=', $linkId)->update(['revoked_at' => now(), 'updated_at' => now()]);
            $this->db->table('public_board_links')->where('id', $linkId)->update(['revoked_at' => null, 'updated_at' => now()]);
            $this->audit->record('public_board.restored', $context->workspaceId, 'project', $projectId, null, ['link_id' => $linkId], $context->sub);
        });
    }

    /** One writer per project: a double click cannot leave two live links (the partial unique index is the floor). */
    private function lock(string $projectId): void
    {
        $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:board-link:{$projectId}"]);
        $this->db->table('public_board_links')->where('project_id', $projectId)->whereNotNull('revoked_at')
            ->where('revoked_at', '<', now()->subMinutes(self::PRUNE_AFTER_MINUTES))->delete();
    }

    private function refuseUnavailable(WorkspaceContext $context, string $projectId): void
    {
        match ($this->links->reason($context, $projectId)) {
            'private' => throw BoardLinkRefused::privateProject(),
            'archived' => throw BoardLinkRefused::archived(),
            'workspace_disabled' => throw BoardLinkRefused::disabled(),
            default => null,
        };
    }

    /** A new token is handed out only where a link may be, and (rule 10) only when the plan has it. */
    private function refuseNew(WorkspaceContext $context, string $projectId): void
    {
        $this->refuseUnavailable($context, $projectId);
        if (! $this->billing->entitlementsFor((string) $context->workspaceId)->enabled('public_board_links.enabled')) {
            throw BoardLinkRefused::notInPlan();
        }
    }

    private function revoke(string $linkId): void
    {
        $this->db->table('public_board_links')->where('id', $linkId)->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    /** @param  array{show_assignees: bool, show_due: bool, show_labels: bool}  $options */
    private function insert(WorkspaceContext $context, string $projectId, array $options): string
    {
        $id = (string) Str::ulid();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db->table('public_board_links')->insert([
            'id' => $id, 'workspace_id' => $context->workspaceId, 'project_id' => $projectId,
            'token_hash' => hash('sha256', $token), 'token_encrypted' => Crypt::encryptString($token),
            'options' => json_encode($options, JSON_THROW_ON_ERROR), 'created_by' => $context->sub,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
