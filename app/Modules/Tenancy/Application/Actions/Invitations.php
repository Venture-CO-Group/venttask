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
use App\Modules\Tenancy\Application\Queries\MembershipRole;
use App\Modules\Tenancy\Application\Queries\Seats;
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\MembershipRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\RateLimiter;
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

    public const DAILY_LIMIT = 200;

    public const RESEND_MINUTES = 10;

    /**
     * M8.0: the SET expression that keeps the link hash being replaced (the last five), so an old link
     * can still lead its addressee to the invitation (never open it). Column values are the old ones.
     */
    public const KEEP_OLD_LINK = 'CASE WHEN token_hash IS NULL THEN previous_token_hashes
        WHEN jsonb_array_length(previous_token_hashes) >= 5 THEN (previous_token_hashes - 0) || to_jsonb(token_hash)
        ELSE previous_token_hashes || to_jsonb(token_hash) END';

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
        private readonly MembershipRole $roles,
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
            if ($role === 'guest' && $grant['role'] === ProjectRole::Admin->value) {
                throw ValidationException::withMessages(['projects' => 'errors.guest_project_admin']); // a guest never administers a project
            }
        }

        // Invitations are e-mail from our domain with a free-text note: a workspace sends a bounded number a day.
        $this->spend($context, count($emails));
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
        // One address is not written to again and again: the claim is one conditional UPDATE, so
        // of two resends at once only one passes — whether or not the first letter has left the queue.
        $claimed = $this->db->table('invitations')->where('id', $invitationId)->where('updated_at', '<=', now()->subMinutes(self::RESEND_MINUTES))
            ->update(['expires_at' => now()->addDays(self::DAYS), 'previous_token_hashes' => $this->db->raw(self::KEEP_OLD_LINK), 'token_hash' => null, 'updated_at' => now()]);
        if ($claimed === 0) {
            throw MembershipRefused::tooManyInvitations();
        }
        $this->spend($context, 1);
        $this->audit->record('invitation.resent', $context->workspaceId, 'invitation', $invitationId, null, null, $context->sub);
        SendInvitation::dispatch((string) $context->workspaceId, $invitationId)->afterCommit();
    }

    /** Every letter — first or resent — is taken from the workspace's daily allowance, atomically. */
    private function spend(WorkspaceContext $context, int $letters): void
    {
        $key = 'venttask:invitations:'.$context->workspaceId;
        if ($letters > RateLimiter::remaining($key, self::DAILY_LIMIT)) {
            throw MembershipRefused::tooManyInvitations();
        }
        RateLimiter::increment($key, 86400, $letters);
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
        $joined = fn (array $memberships) => collect($memberships)->first(fn ($m): bool => $m->workspaceId === $invitation->workspace_id);
        // A retry after a failure further on finds the membership already there and does not ask
        // ventSSO to accept the same invitation twice.
        $membership = $joined($this->mirror->syncFor($sub));
        if ($membership === null) {
            $this->directory->acceptInvitation($invitation->org_id, (string) $invitation->sso_invitation_id, $sub);
            $membership = $joined($this->mirror->syncFor($sub));
        }
        if ($membership === null) {
            throw MembershipRefused::notConfirmed(); // ventSSO has not materialised it: nothing here either
        }
        $this->scope->run(WorkspaceContext::scoped($sub, $invitation->workspace_id, $membership->role), function () use ($sub, $invitation): void {
            $this->db->transaction(function () use ($sub, $invitation): void {
                // The projects are shared with the inviter's rights as they are now: someone who left,
                // was demoted or lost the project meanwhile no longer shares anything.
                $inviter = (string) $invitation->invited_by;
                $role = $this->roles->of($inviter, $invitation->workspace_id);
                $as = $role === null ? null : WorkspaceContext::scoped($inviter, $invitation->workspace_id, $role);
                foreach (json_decode((string) $invitation->project_grants, true) ?: [] as $grant) {
                    if ($as !== null && ($this->projects->roleFor($as, (string) $grant['id'])?->canManage() ?? false)) {
                        $this->memberships->grant($as, (string) $grant['id'], $sub, (string) $grant['role']);
                    }
                }
                $this->audit->record('invitation.accepted', $invitation->workspace_id, 'invitation', $invitation->id, null, ['role' => $invitation->role], $sub);
            });
        });
        // Last: only now is the invitation used up (a failure above leaves it pending, to try again).
        $this->db->select('select venttask_invitation_finish(?, ?, ?, ?)', [$invitation->id, (string) $this->accounts->email($sub), 'accepted', $sub]);
        event(new MemberJoined((string) $invitation->workspace_id, $sub));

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
     * M8.0: what the signed-out page shows to whoever holds the link from the e-mail — only for a link
     * that still works: the workspace's name, who sent it and to which address (to sign in with).
     *
     * @return array{workspace: string, invited_by: string, email: string}|null
     */
    public function preview(string $token): ?array
    {
        $row = $this->db->selectOne('select * from venttask_invitations_for(null, null, ?)', [hash('sha256', $token)]);
        if ($row === null || self::state($row) !== 'pending') {
            return null;
        }

        return ['workspace' => (string) $row->workspace_name, 'invited_by' => (string) $row->invited_by, 'email' => (string) $row->email];
    }

    /** M8.0: the address a working link was sent to — only as a sign-in hint, never shown. */
    public function addressFor(string $token): ?string
    {
        return $this->preview($token)['email'] ?? null;
    }

    /**
     * M8.0: an old link (resent, or an invitation sent again after it ran out) of an invitation to me
     * leads to my pending invitation in the same workspace. Anyone else learns nothing new.
     */
    public function replacementFor(string $sub, string $token): ?string
    {
        $email = $this->accounts->email($sub);
        $old = $email === null ? null : $this->db->selectOne('select * from venttask_invitation_of_old_link(?)', [hash('sha256', $token)]);
        if ($old === null || mb_strtolower((string) $old->email) !== mb_strtolower((string) $email)) {
            return null;
        }
        $pending = collect($this->mine($sub))->first(fn (array $i): bool => $i['state'] === 'pending' && $i['workspace']['slug'] === (string) $old->slug);

        return $pending === null ? null : $pending['id'];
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
