<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Application\Actions;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Tasks\Domain\MailIn;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\MyWorkspaces;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * M6.8 I1 / I2 (spec 23.8, Figma 136:17085 + dev notes 1–2): the signed-in person's own calendar feed
 * ("calendar") and e-mail-to-task address ("email"). Always theirs — no sub ever comes from the client.
 *
 * Create gives the first secret; asked again it regenerates: the old one stops working at once
 * (revoked in the same transaction) and an Undo (60 s, rule 4) brings it back and drops the new one.
 * Revoke works the same way. The secret is kept as its SHA-256 (the lookup) and an APP_KEY-sealed
 * copy (the settings show it again — the M6.6 form-token decision, H58); never logged, never audited
 * (the audit names the row's id). A revoked row stays for the Undo and is pruned after ten minutes.
 */
final class ManagePersonalIntegrations
{
    public const KINDS = ['calendar' => 'calendar_feeds', 'email' => 'inbound_addresses'];

    private const PRUNE_AFTER_MINUTES = 10;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly UndoTokens $undos,
        private readonly AuditLog $audit,
        private readonly AsPerson $asPerson,
        private readonly MyWorkspaces $workspaces,
        private readonly ProjectAccess $projects,
    ) {}

    /**
     * The first secret, or a new one in place of the live one (with an Undo).
     *
     * @return array{id: string, token: string, undo: IssuedUndo|null}
     */
    public function issue(WorkspaceContext $context, string $kind): array
    {
        $table = self::table($kind);

        return $this->db->transaction(function () use ($context, $kind, $table): array {
            // One writer per person and kind: a double click cannot leave two live rows behind.
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:integration:{$kind}:{$context->sub}"]);
            $this->prune($table, $context->sub);
            $live = $this->db->table($table)->where('sub', $context->sub)->whereNull('revoked_at')->first();
            [$token, $hash, $sealed] = self::newToken($kind);
            $id = (string) Str::ulid();
            $row = ['id' => $id, 'sub' => $context->sub, 'token_hash' => $hash, 'token_encrypted' => $sealed, 'created_at' => now(), 'updated_at' => now()];
            if ($live !== null) {
                $this->db->table($table)->where('id', $live->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
                // The new secret keeps the person's choices (projects, descriptions, where tasks land).
                $row += $kind === 'calendar'
                    ? ['project_ids' => (string) $live->project_ids, 'include_description' => (bool) $live->include_description]
                    : ['target_workspace_id' => $live->target_workspace_id, 'target_project_id' => $live->target_project_id];
            } elseif ($kind === 'email') {
                // The first address puts tasks where it was made: my private tasks in this workspace.
                $row += ['target_workspace_id' => $context->workspaceId, 'target_project_id' => null];
            }
            $this->db->table($table)->insert($row);
            $this->audit->record($live === null ? "integration.{$kind}_created" : "integration.{$kind}_regenerated", null, 'integration', $id, null, ['kind' => $kind], $context->sub);
            $undo = $live === null ? null : $this->undos->issue(RestorePersonalIntegration::class, ['kind' => $kind, 'sub' => $context->sub, 'restore' => (string) $live->id, 'drop' => $id]);

            return ['id' => $id, 'token' => $token, 'undo' => $undo];
        });
    }

    /** Turns the live secret off (with an Undo); nothing live → 404. */
    public function revoke(WorkspaceContext $context, string $kind): IssuedUndo
    {
        $table = self::table($kind);

        return $this->db->transaction(function () use ($context, $kind, $table): IssuedUndo {
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:integration:{$kind}:{$context->sub}"]);
            $live = $this->db->table($table)->where('sub', $context->sub)->whereNull('revoked_at')->first();
            if ($live === null) {
                throw new ResourceNotFound;
            }
            $this->db->table($table)->where('id', $live->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            $this->audit->record("integration.{$kind}_revoked", null, 'integration', (string) $live->id, null, ['kind' => $kind], $context->sub);

            return $this->undos->issue(RestorePersonalIntegration::class, ['kind' => $kind, 'sub' => $context->sub, 'restore' => (string) $live->id, 'drop' => null]);
        });
    }

    /**
     * The feed's choices: which projects (none = every task assigned to me) and whether descriptions go too.
     * Only projects the person can see now in one of their workspaces (rule 2) — others are 404.
     *
     * @param  array{project_ids?: list<string>, include_description?: bool}  $changes
     */
    public function updateCalendar(WorkspaceContext $context, array $changes): void
    {
        $update = ['updated_at' => now()];
        if (array_key_exists('project_ids', $changes)) {
            $ids = array_values(array_unique($changes['project_ids']));
            if ($ids !== [] && count($this->visibleProjects($context->sub, $ids)) !== count($ids)) {
                throw new ResourceNotFound;
            }
            $update['project_ids'] = json_encode($ids, JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('include_description', $changes)) {
            $update['include_description'] = (bool) $changes['include_description'];
        }
        $this->updateLive('calendar_feeds', $context->sub, $update);
    }

    /**
     * Where e-mailed tasks land: my private tasks in one of my workspaces, or a project there I may add
     * tasks to. Another workspace or an invisible project is 404; a project I only view is 403.
     */
    public function updateEmailTarget(WorkspaceContext $context, string $workspaceId, ?string $projectId): void
    {
        self::table('email'); // 404 while e-mail to task is switched off
        $membership = collect($this->asPerson->run($context->sub, fn (): array => $this->workspaces->handle($context->sub)))->firstWhere('id', $workspaceId);
        if ($membership === null) {
            throw new ResourceNotFound;
        }
        if ($projectId !== null) {
            // In the person's own scope (RLS: their workspaces only), with their role in the chosen one.
            $role = $this->asPerson->run($context->sub, fn () => $this->projects->rolesFor(WorkspaceContext::scoped($context->sub, $workspaceId, (string) $membership['role']), [$projectId])[$projectId] ?? null);
            if ($role === null) {
                throw new ResourceNotFound;
            }
            if (! $role->canEditTasks()) {
                throw new Forbidden;
            }
        }
        $this->updateLive('inbound_addresses', $context->sub, ['target_workspace_id' => $workspaceId, 'target_project_id' => $projectId, 'updated_at' => now()]);
    }

    /**
     * Of these project ids, the ones the person sees in any of their workspaces (archived ones too).
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function visibleProjects(string $sub, array $ids): array
    {
        return $this->asPerson->run($sub, function () use ($sub, $ids): array {
            $visible = [];
            foreach ($this->workspaces->handle($sub) as $m) {
                $visible = [...$visible, ...array_keys($this->projects->rolesFor(WorkspaceContext::scoped($sub, $m['id'], $m['role']), $ids))];
            }

            return array_values(array_unique(array_map('strval', $visible)));
        });
    }

    /** @param  array<string, mixed>  $update */
    private function updateLive(string $table, string $sub, array $update): void
    {
        $changed = $this->db->table($table)->where('sub', $sub)->whereNull('revoked_at')->update($update);
        if ($changed === 0) {
            throw new ResourceNotFound;
        }
    }

    private function prune(string $table, string $sub): void
    {
        $this->db->table($table)->where('sub', $sub)->whereNotNull('revoked_at')->where('revoked_at', '<', now()->subMinutes(self::PRUNE_AFTER_MINUTES))->delete();
    }

    public static function table(string $kind): string
    {
        // E-mail to task is switched off (backlog M7): no address is made, regenerated, turned off or restored.
        if ($kind === 'email' && ! MailIn::enabled()) {
            throw new ResourceNotFound;
        }

        return self::KINDS[$kind] ?? throw new InvalidArgumentException("Unknown integration {$kind}.");
    }

    /**
     * The calendar feed's token: 32 random bytes, base64url (43 characters, the form-link shape). The
     * address's: 20 random bytes in lower-case base32 (32 characters, valid and case-proof in an e-mail
     * local part). Either way 160+ bits: unguessable, and only the hash is looked up.
     *
     * @return array{0: string, 1: string, 2: string} the token, its SHA-256 and its sealed copy
     */
    public static function newToken(string $kind): array
    {
        $token = $kind === 'calendar'
            ? rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')
            : self::base32(random_bytes(20));

        return [$token, hash('sha256', $token), Crypt::encryptString($token)];
    }

    private static function base32(string $bytes): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz234567';
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }
}
