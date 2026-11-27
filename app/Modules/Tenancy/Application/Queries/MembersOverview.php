<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Application\Queries;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\ProfileNames;
use App\Modules\Platform\Domain\Forbidden;
use App\Modules\Projects\Domain\Contracts\ProjectMemberships;
use App\Modules\Tenancy\Application\Actions\InviteLinks;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;

/**
 * Settings · Members (Figma 116:6744, 116:7630): the people, their role, projects, language and
 * last activity; for owners and admins also the pending invitations and the invite link. Guests
 * do not see the member list (spec 5.1).
 */
final class MembersOverview
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ProfileNames $names,
        private readonly AccountSettings $accounts,
        private readonly ProjectMemberships $projects,
        private readonly Seats $seats,
    ) {}

    /** @return array<string, mixed> */
    public function handle(WorkspaceContext $context): array
    {
        if ($context->role === 'guest') {
            throw new Forbidden;
        }
        $admin = in_array($context->role, ['owner', 'admin'], true);
        $rows = $this->db->table('workspace_members')->where('workspace_id', $context->workspaceId)->limit(5000)->get(['sub', 'role', 'last_seen_at']);
        $subs = $rows->pluck('sub')->map(fn ($s): string => (string) $s)->all();
        $names = $this->names->of($subs);
        $contacts = $this->accounts->contacts($subs);
        $projectCounts = $this->projects->counts();
        $order = ['owner' => 0, 'admin' => 1, 'member' => 2, 'guest' => 3];
        $members = $rows->map(fn (object $r): array => [
            'sub' => (string) $r->sub,
            'name' => $names[(string) $r->sub] ?? '',
            // Addresses are for who manages members (and one's own): not every member needs everyone's.
            'email' => $admin || (string) $r->sub === $context->sub ? ($contacts[(string) $r->sub]['email'] ?? null) : null,
            'locale' => $contacts[(string) $r->sub]['locale'] ?? 'en',
            'role' => (string) $r->role,
            'projects' => $projectCounts[(string) $r->sub] ?? 0,
            'last_seen_at' => $r->last_seen_at,
        ])->sortBy(fn (array $m): string => ($order[$m['role']] ?? 9).mb_strtolower($m['name']))->values()->all();
        $workspace = $this->db->table('workspaces')->where('id', $context->workspaceId)->first(['members_can_invite']);
        $canInvite = $admin || ($context->role === 'member' && (bool) $workspace?->members_can_invite);

        return [
            'members' => $members,
            'seats' => $this->seats->of($context),
            'can' => ['invite' => $canInvite, 'manage' => $admin, 'transfer' => $context->role === 'owner'],
            'invitations' => $admin ? $this->invitations() : [],
            'invite_link' => $admin ? $this->inviteLink() : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function invitations(): array
    {
        $rows = $this->db->table('invitations')->where('status', 'pending')->orderByDesc('created_at')->limit(500)
            ->get(['id', 'email', 'role', 'invited_by', 'sent_at', 'expires_at', 'created_at']);
        $names = $this->names->of($rows->pluck('invited_by')->map(fn ($s): string => (string) $s)->unique()->values()->all());

        return $rows->map(fn (object $r): array => [
            'id' => (string) $r->id, 'email' => (string) $r->email, 'role' => (string) $r->role,
            'invited_by' => ['sub' => (string) $r->invited_by, 'name' => $names[(string) $r->invited_by] ?? ''],
            'sent_at' => $r->sent_at, 'expires_at' => $r->expires_at, 'expired' => strtotime((string) $r->expires_at) <= now()->getTimestamp(),
        ])->all();
    }

    /** @return array{active: bool, url: string|null, allowed_domain: string|null, uses: int, last_used_at: string|null} */
    private function inviteLink(): array
    {
        $link = $this->db->table('invite_links')->whereNull('revoked_at')->first(['token_encrypted', 'allowed_domain', 'uses', 'last_used_at']);

        return [
            'active' => $link !== null, 'url' => $link === null ? null : $this->linkUrl((string) $link->token_encrypted),
            'allowed_domain' => $link?->allowed_domain, 'uses' => (int) ($link->uses ?? 0), 'last_used_at' => $link?->last_used_at,
        ];
    }

    /** The link again for an admin — or nothing if it can no longer be read (a rotated key): they make a new one. */
    private function linkUrl(string $encrypted): ?string
    {
        try {
            return InviteLinks::url(Crypt::decryptString($encrypted));
        } catch (DecryptException) {
            return null;
        }
    }
}
