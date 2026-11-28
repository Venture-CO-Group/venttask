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
use App\Modules\Tenancy\Domain\Contracts\MembershipMirror;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\Events\MemberJoined;
use App\Modules\Tenancy\Domain\MembershipRefused;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The workspace's invite link (spec 5.4): one active at a time; who opens it while signed in joins
 * as a Member — through ventSSO like any invitation — if their address is in the allowed domain.
 * Revocable and renewable; only its hash is stored, so it is shown once, when made.
 */
final class InviteLinks
{
    public const ACTOR = 'system:invite-link';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly IdentityDirectory $directory,
        private readonly MembershipMirror $mirror,
        private readonly WorkspaceScope $scope,
        private readonly AuditLog $audit,
        private readonly AccountSettings $accounts,
        private readonly UndoTokens $undo,
    ) {}

    /**
     * A new link (the previous one stops working).
     *
     * @return array{url: string, allowed_domain: string|null}
     */
    public function renew(WorkspaceContext $context, ?string $domain): array
    {
        $this->requireAdmin($context);
        $domain = $domain === null || trim($domain) === '' ? null : mb_strtolower(ltrim(trim($domain), '@'));
        if ($domain !== null && preg_match('/^(?=.{1,253}$)([a-z0-9-]{1,63}\.)+[a-z]{2,63}$/', $domain) !== 1) {
            throw ValidationException::withMessages(['allowed_domain' => 'errors.invite_link_domain']);
        }
        $token = Str::random(32);
        $this->db->table('invite_links')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->db->table('invite_links')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $context->workspaceId, 'token_hash' => hash('sha256', $token), 'token_encrypted' => Crypt::encryptString($token),
            'allowed_domain' => $domain, 'created_by' => $context->sub, 'created_at' => now(),
        ]);
        $this->audit->record('invite_link.renewed', $context->workspaceId, 'workspace', $context->workspaceId, null, ['allowed_domain' => $domain], $context->sub);

        return ['url' => self::url($token), 'allowed_domain' => $domain];
    }

    /** Turns the link off; the Undo turns the same link back on (rule 4). */
    public function revoke(WorkspaceContext $context): IssuedUndo
    {
        $this->requireAdmin($context);
        $id = $this->db->table('invite_links')->whereNull('revoked_at')->value('id');
        if (! is_string($id)) {
            throw new ResourceNotFound;
        }
        $this->db->table('invite_links')->where('id', $id)->update(['revoked_at' => now()]);
        $this->audit->record('invite_link.revoked', $context->workspaceId, 'workspace', $context->workspaceId, null, null, $context->sub);

        return $this->undo->issue(RestoreInviteLink::class, ['link_id' => $id]);
    }

    public function restore(WorkspaceContext $context, string $linkId): void
    {
        $this->requireAdmin($context);
        if ($this->db->table('invite_links')->whereNull('revoked_at')->exists()) {
            return; // a newer link is on: that one stays
        }
        $this->db->table('invite_links')->where('id', $linkId)->update(['revoked_at' => null]);
        $this->audit->record('invite_link.restored', $context->workspaceId, 'workspace', $context->workspaceId, null, null, $context->sub);
    }

    public static function url(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/join/'.$token;
    }

    /** @return array{name: string, slug: string}|null what the link leads to (for the join page) */
    public function peek(string $token): ?array
    {
        $link = $this->db->selectOne('select * from venttask_invite_link_for(?)', [hash('sha256', $token)]);

        return $link === null ? null : ['name' => (string) $link->workspace_name, 'slug' => (string) $link->slug];
    }

    /** @return array{slug: string} */
    public function join(string $sub, string $token): array
    {
        $link = $this->db->selectOne('select * from venttask_invite_link_for(?)', [hash('sha256', $token)]);
        if ($link === null) {
            throw MembershipRefused::invitationGone();
        }
        $email = $this->accounts->email($sub);
        // Byte-wise on plain ASCII only: a look-alike letter (e.g. the Kelvin sign for "k") folds to
        // the allowed domain under Unicode lower-casing but is another domain.
        $domain = $email === null ? '' : substr((string) strrchr($email, '@'), 1);
        if ($email === null || ($link->allowed_domain !== null && (preg_match('/^[\x21-\x7e]+$/', $domain) !== 1 || strtolower($domain) !== $link->allowed_domain))) {
            throw MembershipRefused::domainNotAllowed();
        }
        $already = collect($this->mirror->syncFor($sub))->contains(fn ($m): bool => $m->workspaceId === $link->workspace_id);
        if (! $already) {
            $invitation = $this->directory->invite((string) $link->org_id, $email, 'member', $this->accounts->locale($sub), self::ACTOR);
            $this->directory->acceptInvitation((string) $link->org_id, $invitation, $sub);
            if (! collect($this->mirror->syncFor($sub))->contains(fn ($m): bool => $m->workspaceId === $link->workspace_id)) {
                throw MembershipRefused::notConfirmed();
            }
            $this->scope->run(WorkspaceContext::scoped(self::ACTOR, (string) $link->workspace_id, 'owner'), function () use ($link, $sub): void {
                $this->db->table('invite_links')->where('id', $link->id)->update(['uses' => $this->db->raw('uses + 1'), 'last_used_at' => now()]);
                $this->audit->record('invite_link.joined', (string) $link->workspace_id, 'member', $sub, null, ['role' => 'member'], $sub);
            });
            event(new MemberJoined((string) $link->workspace_id, $sub, via: 'link'));
        }

        return ['slug' => (string) $link->slug];
    }

    private function requireAdmin(WorkspaceContext $context): void
    {
        if (! in_array($context->role, ['owner', 'admin'], true)) {
            throw new Forbidden;
        }
        if ($this->db->table('workspaces')->where('id', $context->workspaceId)->doesntExist()) {
            throw new ResourceNotFound;
        }
    }
}
