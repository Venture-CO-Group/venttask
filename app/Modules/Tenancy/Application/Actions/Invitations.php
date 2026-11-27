<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Actions;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Projects\Application\Queries\ProjectAccess;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Projects\Domain\ProjectRole;
use App\Modules\Tenancy\Application\Jobs\SendInvitation;
use App\Modules\Tenancy\Application\Queries\Seats;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\MembershipRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invitations (spec 5.4). "ventTask initiates, ventSSO materialises": inviting asks ventSSO to
 * invite; accepting asks ventSSO to accept and then mirrors the membership ventSSO reports — no
 * membership exists here before that. Only the addressed account may accept. A seat limit never
 * blocks an invitation: the answer says how many seats are left.
 */
final class Invitations
{
    public const ROLES = ['admin', 'member', 'guest'];

    public const MAX_PER_REQUEST = 50;

    public const DAYS = 7;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly IdentityDirectory $directory,
        private readonly MembershipMirror $mirror,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly AccountSettings $accounts,
        private readonly ProjectAccess $projects,
        private readonly ProjectMemberships $memberships,
        private readonly Seats $seats,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * @param  list<string>  $emails
     * @param  list<array{id: string, role: string}>  $projects
     * @return array{invited: list<array{id: string, email: string}>, skipped: list<array{email: string, reason: string}>, seats: array<string, int>}
     */
    public function invite(WorkspaceContext $context, array $emails, string $role, ?string $locale, ?string $note, array $projects): array
    {
        $this->requireInviter($context, $role, $projects !== []);
        $emails = array_values(array_unique(array_map(fn (string $e): string => mb_strtolower(trim($e)), $emails)));
        if ($emails === [] || count($emails) > self::MAX_PER_REQUEST) {
            throw ValidationException::withMessages(['emails' => 'errors.invite_emails_count']);
        }
        foreach ($emails as $i => $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 254) {
                throw ValidationException::withMessages(["emails.{$i}" => 'errors.invite_email_invalid']);
            }
        }
        foreach ($projects as $grant) {
            $mine = $this->projects->roleFor($context, $grant['id']);
            if ($mine === null) {
                throw new ResourceNotFound;
            }
            if (! $mine->canManage() || ProjectRole::tryFrom($grant['role']) === null) {
                throw new Forbidden; // only a project admin shares a project
            }
        }

        $workspace = $this->db->table('workspaces')->where('id', $context->workspaceId)->first(['org_id']);
        $members = $this->db->table('workspace_members')->pluck('sub')->map(fn ($s): string => (string) $s)->all();
        $memberEmails = array_filter(array_map(fn (array $c): ?string => $c['email'] === null ? null : mb_strtolower($c['email']), $this->accounts->contacts($members)));
        $pending = $this->db->table('invitations')->where('status', 'pending')->where('expires_at', '>', now())->pluck('email')->map(fn ($e): string => mb_strtolower((string) $e))->all();

        $invited = [];
        $skipped = [];
        foreach ($emails as $email) {
            if (in_array($email, $memberEmails, true)) {
                $skipped[] = ['email' => $email, 'reason' => 'already_member'];

                continue;
            }
            if (in_array($email, $pending, true)) {
                $skipped[] = ['email' => $email, 'reason' => 'already_invited'];

                continue;
            }
            $id = $this->db->transaction(function () use ($context, $workspace, $email, $role, $locale, $note, $projects): string {
                // An expired one gives way to the new one.
                $this->db->table('invitations')->where('status', 'pending')->whereRaw('lower(email) = ?', [$email])->update(['status' => 'revoked', 'updated_at' => now()]);
                $ssoId = $this->directory->invite((string) $workspace->org_id, $email, $role, $locale ?? 'en', $context->sub);
                $id = (string) Str::ulid();
                $this->db->table('invitations')->insert([
                    'id' => $id, 'workspace_id' => $context->workspaceId, 'email' => $email, 'role' => $role, 'locale' => $locale,
                    'note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500),
                    'project_grants' => json_encode(array_map(fn (array $g): array => ['id' => $g['id'], 'role' => $g['role']], $projects), JSON_THROW_ON_ERROR),
                    'invited_by' => $context->sub, 'sso_invitation_id' => $ssoId, 'expires_at' => now()->addDays(self::DAYS),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->audit->record('invitation.created', $context->workspaceId, 'invitation', $id, null, ['role' => $role, 'projects' => count($projects)], $context->sub);

                return $id;
            });
            SendInvitation::dispatch((string) $context->workspaceId, $id)->afterCommit();
            $invited[] = ['id' => $id, 'email' => $email];
        }

        return ['invited' => $invited, 'skipped' => $skipped, 'seats' => $this->seats->of($context)];
    }

    /** A fresh link and a fresh week (the old link stops working). */
    public function resend(WorkspaceContext $context, string $invitationId): void
    {
        $invitation = $this->pendingOne($context, $invitationId);
        $this->requireInviter($context, (string) $invitation->role);
        $this->requireOwnInvitation($context, $invitation);
        $this->db->table('invitations')->where('id', $invitationId)->update(['expires_at' => now()->addDays(self::DAYS), 'token_hash' => null, 'updated_at' => now()]);
        $this->audit->record('invitation.resent', $context->workspaceId, 'invitation', $invitationId, null, null, $context->sub);
        SendInvitation::dispatch((string) $context->workspaceId, $invitationId)->afterCommit();
    }

    /** Revokes it in ventSSO and here; the Undo invites again with the same link (rule 4). */
    public function revoke(WorkspaceContext $context, string $invitationId): IssuedUndo
    {
        $invitation = $this->pendingOne($context, $invitationId);
        $this->requireInviter($context, (string) $invitation->role);
        $this->requireOwnInvitation($context, $invitation);
        if (is_string($invitation->sso_invitation_id)) {
            $this->directory->revokeInvitation($this->orgId($context), $invitation->sso_invitation_id);
        }
        $this->db->table('invitations')->where('id', $invitationId)->update(['status' => 'revoked', 'updated_at' => now()]);
        $this->audit->record('invitation.revoked', $context->workspaceId, 'invitation', $invitationId, null, null, $context->sub);

        return $this->undo->issue(RestoreInvitation::class, ['invitation_id' => $invitationId]);
    }

    public function restore(WorkspaceContext $context, string $invitationId): void
    {
        $invitation = $this->db->table('invitations')->where('id', $invitationId)->where('status', 'revoked')->first();
        if ($invitation === null || $this->db->table('invitations')->where('status', 'pending')->whereRaw('lower(email) = ?', [mb_strtolower((string) $invitation->email)])->exists()) {
            return; // already invited again meanwhile
        }
        $this->requireInviter($context, (string) $invitation->role);
        $this->requireOwnInvitation($context, $invitation);
        $ssoId = $this->directory->invite($this->orgId($context), (string) $invitation->email, (string) $invitation->role, (string) ($invitation->locale ?? 'en'), $context->sub);
        $this->db->table('invitations')->where('id', $invitationId)->update(['status' => 'pending', 'sso_invitation_id' => $ssoId, 'updated_at' => now()]);
        $this->audit->record('invitation.restored', $context->workspaceId, 'invitation', $invitationId, null, null, $context->sub);
    }

    private function orgId(WorkspaceContext $context): string
    {
        return (string) $this->db->table('workspaces')->where('id', $context->workspaceId)->value('org_id');
    }

    /**
     * The addressed account takes it: ventSSO accepts, the mirror brings the membership, the
     * projects it named are shared.
     *
     * @return array{slug: string}
     */
    public function accept(string $sub, string $invitationId): array
    {
        $invitation = $this->forMe($sub, $invitationId);
        $this->directory->acceptInvitation($invitation->org_id, (string) $invitation->sso_invitation_id, $sub);
        $memberships = $this->mirror->syncFor($sub);
        $membership = collect($memberships)->first(fn ($m): bool => $m->workspaceId === $invitation->workspace_id);
        if ($membership === null) {
            throw MembershipRefused::notConfirmed(); // ventSSO has not materialised it: nothing here either
        }
        $email = (string) $this->accounts->email($sub);
        $this->db->select('select venttask_invitation_finish(?, ?, ?, ?)', [$invitation->id, $email, 'accepted', $sub]);
        $this->scope->run(WorkspaceContext::scoped($sub, $invitation->workspace_id, $membership->role), function () use ($sub, $invitation): void {
            foreach (json_decode((string) $invitation->project_grants, true) ?: [] as $grant) {
                if ($this->db->table('projects')->where('id', $grant['id'])->whereNull('deleted_at')->exists()) {
                    $this->memberships->grant(WorkspaceContext::scoped((string) $invitation->invited_by, $invitation->workspace_id, 'owner'), (string) $grant['id'], $sub, (string) $grant['role']);
                }
            }
            $this->audit->record('invitation.accepted', $invitation->workspace_id, 'invitation', $invitation->id, null, ['role' => $invitation->role], $sub);
        });

        return ['slug' => $invitation->slug];
    }

    public function decline(string $sub, string $invitationId): void
    {
        $invitation = $this->forMe($sub, $invitationId);
        if (is_string($invitation->sso_invitation_id)) {
            $this->directory->revokeInvitation($invitation->org_id, $invitation->sso_invitation_id);
        }
        $this->db->select('select venttask_invitation_finish(?, ?, ?, ?)', [$invitation->id, (string) $this->accounts->email($sub), 'declined', $sub]);
    }

    /**
     * What the link in the e-mail points at — whoever opens it learns only the workspace's name.
     *
     * @return array{id: string, for_me: bool, state: string, workspace: array{name: string, slug: string}, role: string, invited_by: string, expires_at: string}|null
     */
    public function byToken(string $sub, string $token): ?array
    {
        $row = $this->db->selectOne('select * from venttask_invitations_for(null, null, ?)', [hash('sha256', $token)]);
        if ($row === null) {
            return null;
        }
        $email = $this->accounts->email($sub);

        return [
            'id' => (string) $row->id, 'for_me' => $email !== null && mb_strtolower($email) === mb_strtolower((string) $row->email),
            'state' => self::state($row), 'workspace' => ['name' => (string) $row->workspace_name, 'slug' => (string) $row->slug],
            'role' => (string) $row->role, 'invited_by' => (string) $row->invited_by, 'expires_at' => (string) $row->expires_at,
        ];
    }

    /**
     * My pending invitations, across workspaces (the switcher; spec 5.5).
     *
     * @return list<array{id: string, workspace: array{name: string, slug: string}, role: string, invited_by: string, state: string, expires_at: string}>
     */
    public function mine(string $sub): array
    {
        $email = $this->accounts->email($sub);
        if ($email === null) {
            return [];
        }

        return array_values(array_map(fn (object $row): array => [
            'id' => (string) $row->id, 'workspace' => ['name' => (string) $row->workspace_name, 'slug' => (string) $row->slug],
            'role' => (string) $row->role, 'invited_by' => (string) $row->invited_by, 'state' => self::state($row), 'expires_at' => (string) $row->expires_at,
        ], $this->db->select('select * from venttask_invitations_for(?, null, null)', [$email])));
    }

    private static function state(object $row): string
    {
        return $row->status === 'pending' && strtotime((string) $row->expires_at) <= now()->getTimestamp() ? 'expired' : (string) $row->status;
    }

    private function forMe(string $sub, string $invitationId): object
    {
        $email = $this->accounts->email($sub);
        $row = $email === null ? null : $this->db->selectOne('select * from venttask_invitations_for(?, ?, null)', [$email, $invitationId]);
        if ($row === null) {
            throw new ResourceNotFound; // not addressed to me: as if it did not exist
        }
        if (self::state($row) !== 'pending') {
            throw MembershipRefused::invitationGone();
        }

        return $row;
    }

    private function pendingOne(WorkspaceContext $context, string $invitationId): object
    {
        $row = $this->db->table('invitations')->where('id', $invitationId)->where('status', 'pending')->first();
        if ($row === null) {
            throw new ResourceNotFound;
        }

        return $row;
    }

    /** A member handles only the invitations they sent; owners and admins handle all. */
    private function requireOwnInvitation(WorkspaceContext $context, object $invitation): void
    {
        if (! in_array($context->role, ['owner', 'admin'], true) && $invitation->invited_by !== $context->sub) {
            throw new Forbidden;
        }
    }

    /**
     * spec 5.3: owners and admins invite anyone; members invite members when the workspace allows
     * it, and guests into projects they are project admin of (checked per project by invite()).
     */
    private function requireInviter(WorkspaceContext $context, string $role, bool $intoProjects = true): void
    {
        if (! in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'errors.invite_role']);
        }
        if (in_array($context->role, ['owner', 'admin'], true)) {
            return;
        }
        $allowed = $context->role === 'member' && match ($role) {
            'member' => (bool) $this->db->table('workspaces')->where('id', $context->workspaceId)->value('members_can_invite'),
            'guest' => $intoProjects,
            default => false,
        };
        if (! $allowed) {
            throw new Forbidden;
        }
    }
}
