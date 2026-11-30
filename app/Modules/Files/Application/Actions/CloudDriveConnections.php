<?php

declare(strict_types=1);

namespace App\Modules\Files\Application\Actions;

use App\Modules\Files\Application\Jobs\FinishCloudDriveDisconnect;
use App\Modules\Files\Domain\CloudDrive\CloudDriveAccess;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\UndoTokens;
use App\Modules\Platform\Domain\IssuedUndo;
use App\Modules\Platform\Domain\ResourceNotFound;
use App\Modules\Platform\Domain\Secret;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * M6.8 G1 (spec 23.8, Figma 136:17085 dev note 3, 146:24601 dev note 1): a member's own Google account
 * for the Drive picker. Always the signed-in person's — no sub ever comes from the client.
 *
 * Connect: OAuth 2.0 authorization code with PKCE (S256). The state is 32 random bytes, single-use,
 * ten minutes, bound to the person and the workspace it started in (kept server-side under its hash,
 * the PKCE verifier sealed with APP_KEY). The callback refuses a grant broader than drive.file (+ openid,
 * email) and an account outside the workspace's allowed domains — both revoked at Google at once,
 * never stored. The refresh token is kept only sealed (VENTTASK_TOKEN_KEK, crypto-core; the row's id
 * and sub as associated data).
 *
 * Use: every picker opening mints a short-lived access token, re-checking that the workspace has Drive
 * on, that the account's domain is still allowed there, and that Google still honours the grant (if
 * not: "not connected" — connecting again replaces the row and revokes the old grant).
 *
 * Disconnect: the token stops at once (revoked_at) with an Undo (60 s, rule 4); a job revokes it at
 * Google and deletes the row once the Undo has passed. Erasure and losing the last membership delete
 * the connection outright. Links already made stay as plain links either way.
 */
final class CloudDriveConnections
{
    /** What Google may grant: drive.file and the identity scopes for the address and the domain. */
    public const ALLOWED_SCOPES = [
        'https://www.googleapis.com/auth/drive.file',
        'openid',
        'email',
        'https://www.googleapis.com/auth/userinfo.email',
    ];

    public const REQUIRED_SCOPE = 'https://www.googleapis.com/auth/drive.file';

    private const STATE_TTL = 600;

    private const CACHE_PREFIX = 'venttask:drive:oauth:';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CloudDriveLinker $linker,
        private readonly SecretSealer $sealer,
        private readonly Repository $cache,
        private readonly UndoTokens $undos,
        private readonly AuditLog $audit,
        private readonly WorkspaceIntegrations $integrations,
        private readonly AsPerson $asPerson,
    ) {}

    /**
     * Where to send the person to connect their Google account (Drive must be on in this workspace).
     *
     * @param  string  $slug  the workspace's slug (the page to come back to must be inside it)
     */
    public function begin(WorkspaceContext $context, string $slug, ?string $returnTo): string
    {
        $this->ensureUsable($context);
        if (! $this->sealer->available()) {
            throw CloudDriveRefused::unavailable(); // nowhere safe to keep the token: no connect
        }
        $state = self::random(32);
        $verifier = self::random(48);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $this->cache->put(self::CACHE_PREFIX.hash('sha256', $state), [
            'sub' => $context->sub,
            'workspace_id' => $context->workspaceId,
            'return_to' => self::safeReturn($slug, $returnTo),
            'verifier' => Crypt::encryptString($verifier),
        ], self::STATE_TTL);

        return $this->linker->authorizationUrl($state, $challenge, null);
    }

    /**
     * Google sent the person back. Single-use state, same person; a refused consent is not an error.
     *
     * A refusal after a valid state goes back to the page it started from with its code (error); an
     * unknown, reused, expired or someone else's state is thrown (there is no page to go back to).
     *
     * @return array{return_to: string, outcome: 'connected'|'cancelled'|'error', error: string|null}
     *
     * @throws CloudDriveRefused
     */
    public function finish(string $sub, string $state, ?string $code, ?string $error): array
    {
        $pending = $state === '' ? null : $this->cache->pull(self::CACHE_PREFIX.hash('sha256', $state));
        if (! is_array($pending) || ! is_string($pending['sub'] ?? null) || ! hash_equals($pending['sub'], $sub)) {
            throw CloudDriveRefused::handshake();
        }
        $returnTo = (string) $pending['return_to'];
        if ($error !== null || $code === null || $code === '') {
            return ['return_to' => $returnTo, 'outcome' => 'cancelled', 'error' => null];
        }
        try {
            $this->connect($sub, $pending, $code);
        } catch (CloudDriveRefused $refused) {
            return ['return_to' => $returnTo, 'outcome' => 'error', 'error' => $refused->errorCode()];
        }

        return ['return_to' => $returnTo, 'outcome' => 'connected', 'error' => null];
    }

    /**
     * @param  array<string, mixed>  $pending
     *
     * @throws CloudDriveRefused
     */
    private function connect(string $sub, array $pending, string $code): void
    {
        if (! $this->linker->available() || ! $this->sealer->available()) {
            throw CloudDriveRefused::unavailable();
        }
        try {
            $verifier = new Secret(Crypt::decryptString((string) $pending['verifier']));
        } catch (Throwable) {
            throw CloudDriveRefused::handshake();
        }
        $grant = $this->linker->exchange($code, $verifier);

        // drive.file only: anything broader (drive, drive.readonly, …) or other is refused and revoked.
        $extra = array_diff($grant->scopes, self::ALLOWED_SCOPES);
        if ($extra !== [] || ! in_array(self::REQUIRED_SCOPE, $grant->scopes, true)) {
            $this->linker->revoke($grant->refreshToken);
            Log::warning('drive.scope_refused', ['event' => 'drive.scope_refused', 'workspace_id' => $pending['workspace_id'] ?? null]);
            throw CloudDriveRefused::scope();
        }
        $workspaceId = (string) $pending['workspace_id'];
        $settings = $this->asPerson->run($sub, fn (): array => $this->integrations->of($workspaceId, 'google_drive'));
        if (! WorkspaceIntegrations::domainAllowed($settings['allowed_domains'], $grant->domain)) {
            $this->linker->revoke($grant->refreshToken);
            throw CloudDriveRefused::domain();
        }

        $replaced = $this->db->transaction(function () use ($sub, $grant): ?object {
            $provider = $this->linker->provider();
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:drive:connection:{$provider}:{$sub}"]);
            $previous = $this->db->table('oauth_connections')->where('sub', $sub)->where('provider', $provider)->whereNull('revoked_at')->first();
            if ($previous !== null) {
                $this->db->table('oauth_connections')->where('id', $previous->id)->delete();
            }
            $id = (string) Str::ulid();
            $this->db->table('oauth_connections')->insert([
                'id' => $id, 'sub' => $sub, 'provider' => $provider,
                'account_email' => $grant->emailVerified ? $grant->email : null,
                'account_domain' => $grant->domain,
                'scopes' => implode(' ', $grant->scopes),
                'refresh_token_sealed' => $this->sealer->seal($grant->refreshToken, self::aad($provider, $sub, $id)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('integration.drive_connected', null, 'oauth_connection', $id, null, ['provider' => $provider], $sub);

            return $previous;
        });
        if ($replaced !== null) {
            $this->revokeRow($replaced); // the earlier grant goes at Google too
        }
    }

    /**
     * What the browser needs to open the picker now: a short-lived drive.file access token and the
     * picker's public configuration (never the client secret, never the refresh token).
     *
     * @return array{access_token: string, expires_at: string, client_id: string, api_key: string, app_id: string, max_items: int}
     */
    public function picker(WorkspaceContext $context): array
    {
        $access = $this->access($context);

        return [
            'access_token' => $access->token->reveal(),
            'expires_at' => $access->expiresAt->format(DATE_ATOM),
            ...$this->linker->pickerConfig(),
            'max_items' => (int) config('venttask.google_drive.max_items'),
        ];
    }

    /**
     * A fresh access token for this person in this workspace, after every check: Drive on here, a live
     * connection, its domain allowed here, the grant still drive.file. A grant Google no longer honours
     * is closed here too (the card then says "not connected").
     */
    public function access(WorkspaceContext $context): CloudDriveAccess
    {
        $settings = $this->ensureUsable($context);
        $row = $this->live($context->sub);
        if ($row === null) {
            throw CloudDriveRefused::notConnected();
        }
        if (! WorkspaceIntegrations::domainAllowed($settings['allowed_domains'], $row->account_domain === null ? null : (string) $row->account_domain)) {
            throw CloudDriveRefused::domain();
        }
        try {
            $refresh = $this->sealer->open((string) $row->refresh_token_sealed, self::aad((string) $row->provider, $context->sub, (string) $row->id));
        } catch (Throwable) {
            throw CloudDriveRefused::notConnected();
        }
        // Revoked at Google (or expired): "not connected" — the browser connects again, which replaces the row.
        $access = $this->linker->accessToken($refresh);
        if ($access->scopes !== [] && array_diff($access->scopes, self::ALLOWED_SCOPES) !== []) {
            throw CloudDriveRefused::scope();
        }
        $this->db->table('oauth_connections')->where('id', $row->id)->update(['last_used_at' => now()]);

        return $access;
    }

    /** Disconnect: the token stops now; an Undo (60 s) brings it back, then it is revoked at Google. */
    public function disconnect(WorkspaceContext $context): IssuedUndo
    {
        return $this->db->transaction(function () use ($context): IssuedUndo {
            $provider = $this->linker->provider();
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:drive:connection:{$provider}:{$context->sub}"]);
            $row = $this->live($context->sub);
            if ($row === null) {
                throw new ResourceNotFound;
            }
            $this->db->table('oauth_connections')->where('id', $row->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            $this->audit->record('integration.drive_disconnected', null, 'oauth_connection', (string) $row->id, null, null, $context->sub);
            FinishCloudDriveDisconnect::dispatch((string) $row->id)->afterCommit()->delay(now()->addSeconds(90));

            return $this->undos->issue(RestoreCloudDriveConnection::class, ['sub' => $context->sub, 'connection_id' => (string) $row->id]);
        });
    }

    /** The Undo of a disconnect: only the person's own, only while nothing newer is connected. */
    public function restore(WorkspaceContext $context, string $connectionId): void
    {
        $this->db->transaction(function () use ($context, $connectionId): void {
            $provider = $this->linker->provider();
            $this->db->select('select pg_advisory_xact_lock(hashtext(?))', ["venttask:drive:connection:{$provider}:{$context->sub}"]);
            $row = $this->db->table('oauth_connections')->where('id', $connectionId)->where('sub', $context->sub)->whereNotNull('revoked_at')->first();
            if ($row === null || $this->live($context->sub) !== null) {
                throw new ResourceNotFound; // already revoked at Google, or connected again since
            }
            $this->db->table('oauth_connections')->where('id', $connectionId)->update(['revoked_at' => null, 'updated_at' => now()]);
            $this->audit->record('integration.drive_restored', null, 'oauth_connection', $connectionId, null, null, $context->sub);
        });
    }

    /** After the Undo window: a still-disconnected grant is revoked at Google and its row deleted. */
    public function finishDisconnect(string $connectionId): void
    {
        $row = $this->db->table('oauth_connections')->where('id', $connectionId)->whereNotNull('revoked_at')
            ->where('revoked_at', '<=', now()->subSeconds(60))->first();
        if ($row !== null) {
            $this->revokeRow($row);
            $this->db->table('oauth_connections')->where('id', $connectionId)->delete();
        }
    }

    /** Erasure or the last membership gone (spec 18, M6.8): every grant of the person revoked and deleted. */
    public function forget(string $sub): void
    {
        foreach ($this->db->table('oauth_connections')->where('sub', $sub)->get() as $row) {
            $this->revokeRow($row);
            $this->db->table('oauth_connections')->where('id', $row->id)->delete();
        }
    }

    /**
     * The card: connected or not, and to which account (never a token).
     *
     * @return array{connected: bool, email: string|null, domain: string|null, connected_at: string|null}
     */
    public function status(string $sub): array
    {
        $row = $this->live($sub);

        return [
            'connected' => $row !== null,
            'email' => $row?->account_email === null ? null : (string) $row->account_email,
            'domain' => $row?->account_domain === null ? null : (string) $row->account_domain,
            'connected_at' => $row === null ? null : (new \DateTimeImmutable((string) $row->created_at))->format(DATE_ATOM),
        ];
    }

    /** @return array{enabled: bool, allowed_domains: list<string>} */
    private function ensureUsable(WorkspaceContext $context): array
    {
        if (! $this->linker->available()) {
            throw CloudDriveRefused::unavailable();
        }
        $settings = $this->integrations->of((string) $context->workspaceId, 'google_drive');
        if (! $settings['enabled']) {
            throw CloudDriveRefused::disabled();
        }

        return $settings;
    }

    private function live(string $sub): ?object
    {
        return $this->db->table('oauth_connections')->where('sub', $sub)->where('provider', $this->linker->provider())->whereNull('revoked_at')->first();
    }

    private function revokeRow(object $row): void
    {
        try {
            $this->linker->revoke($this->sealer->open((string) $row->refresh_token_sealed, self::aad((string) $row->provider, (string) $row->sub, (string) $row->id)));
        } catch (Throwable) {
            Log::warning('drive.revoke_skipped', ['event' => 'drive.revoke_skipped', 'connection_id' => (string) $row->id]);
        }
    }

    public static function aad(string $provider, string $sub, string $id): string
    {
        return "venttask:oauth:{$provider}:{$sub}:{$id}";
    }

    /** The page to come back to: inside this workspace, a path only (no scheme, host or //). */
    public static function safeReturn(string $slug, ?string $returnTo): string
    {
        $home = '/w/'.$slug;
        if ($returnTo === null || preg_match('#^/w/'.preg_quote($slug, '#').'(?:[/?][A-Za-z0-9/_\-.~?=&%]*)?$#', $returnTo) !== 1 || str_contains($returnTo, '//')) {
            return $home;
        }

        return $returnTo;
    }

    private static function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
