<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\CloudDrive;

use App\Modules\Files\Domain\CloudDrive\CloudDriveAccess;
use App\Modules\Files\Domain\CloudDrive\CloudDriveGrant;
use App\Modules\Files\Domain\CloudDrive\CloudDriveItem;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Platform\Domain\Secret;
use DateTimeImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M6.8 G1 — Google Drive behind GOOGLE_DRIVE_LIVE (off until the owner sets it up, HUMAN-QUEUE H38).
 *
 * OAuth 2.0 authorization code + PKCE (S256), access_type=offline for a refresh token, prompt=consent,
 * no include_granted_scopes (an earlier, broader grant must never ride along). Scope: drive.file only,
 * plus openid + email for the account's address and its Workspace domain (hd). The ID token comes
 * straight from Google's token endpoint over TLS (OIDC Core 3.1.3.7): its issuer, audience and expiry
 * are checked here; the signature check is not needed on this channel.
 *
 * The Drive API is asked only for an item's metadata (id, name, mimeType, iconLink, webViewLink) — never
 * its content. Tokens travel only in request bodies or the Authorization header and are never logged:
 * every failure is turned into our own refusal without the HTTP client's message.
 */
final class GoogleDriveLinker implements CloudDriveLinker
{
    public const SCOPES = ['https://www.googleapis.com/auth/drive.file', 'openid', 'email'];

    private const FOLDER = 'application/vnd.google-apps.folder';

    /** @param  array<string, mixed>  $config  venttask.google_drive */
    public function __construct(private readonly Factory $http, private readonly array $config) {}

    public function provider(): string
    {
        return 'google';
    }

    public function available(): bool
    {
        foreach (['client_id', 'client_secret', 'api_key', 'app_id', 'redirect_uri'] as $key) {
            if (! is_string($this->config[$key] ?? null) || trim((string) $this->config[$key]) === '') {
                return false;
            }
        }

        return true;
    }

    public function pickerConfig(): array
    {
        $this->ready();

        return ['client_id' => (string) $this->config['client_id'], 'api_key' => (string) $this->config['api_key'], 'app_id' => (string) $this->config['app_id']];
    }

    public function authorizationUrl(string $state, string $codeChallenge, ?string $loginHint): string
    {
        $this->ready();
        $query = [
            'response_type' => 'code',
            'client_id' => (string) $this->config['client_id'],
            'redirect_uri' => (string) $this->config['redirect_uri'],
            'scope' => implode(' ', self::SCOPES),
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'access_type' => 'offline',
            'prompt' => 'consent',
        ];
        if ($loginHint !== null && $loginHint !== '') {
            $query['login_hint'] = $loginHint;
        }

        return (string) $this->config['auth_url'].'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(string $code, Secret $verifier): CloudDriveGrant
    {
        $this->ready();
        $body = $this->post((string) $this->config['token_url'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier->reveal(),
            'client_id' => (string) $this->config['client_id'],
            'client_secret' => (string) $this->config['client_secret'],
            'redirect_uri' => (string) $this->config['redirect_uri'],
        ], CloudDriveRefused::handshake());
        $refresh = $body['refresh_token'] ?? null;
        $idToken = $body['id_token'] ?? null;
        if (! is_string($refresh) || $refresh === '' || ! is_string($idToken)) {
            if (is_string($body['access_token'] ?? null)) {
                $this->revoke(new Secret((string) $body['access_token']));
            }
            throw CloudDriveRefused::handshake();
        }
        $claims = $this->claims($idToken);
        if ($claims === null) {
            $this->revoke(new Secret($refresh));
            throw CloudDriveRefused::handshake();
        }

        return new CloudDriveGrant(
            new Secret($refresh),
            self::scopes($body['scope'] ?? ''),
            is_string($claims['email'] ?? null) ? strtolower((string) $claims['email']) : null,
            ($claims['email_verified'] ?? false) === true || ($claims['email_verified'] ?? null) === 'true',
            is_string($claims['hd'] ?? null) ? strtolower((string) $claims['hd']) : null,
        );
    }

    public function accessToken(Secret $refreshToken): CloudDriveAccess
    {
        $this->ready();
        $body = $this->post((string) $this->config['token_url'], [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken->reveal(),
            'client_id' => (string) $this->config['client_id'],
            'client_secret' => (string) $this->config['client_secret'],
        ], CloudDriveRefused::notConnected());
        if (! is_string($body['access_token'] ?? null)) {
            throw CloudDriveRefused::notConnected();
        }
        $seconds = max(60, min(3600, (int) ($body['expires_in'] ?? 3600)));

        return new CloudDriveAccess(new Secret((string) $body['access_token']), new DateTimeImmutable("+{$seconds} seconds"), self::scopes($body['scope'] ?? ''));
    }

    public function item(CloudDriveAccess $access, string $id): ?CloudDriveItem
    {
        $this->ready();
        try {
            $response = $this->http->timeout(10)->connectTimeout(5)->acceptJson()
                ->withToken($access->token->reveal())
                ->get(rtrim((string) $this->config['api_base_url'], '/').'/files/'.rawurlencode($id), ['fields' => 'id,name,mimeType,iconLink,webViewLink', 'supportsAllDrives' => 'true']);
        } catch (Throwable) {
            throw CloudDriveRefused::unavailable();
        }
        if (in_array($response->status(), [403, 404], true)) {
            return null;
        }
        if ($response->status() === 401) {
            throw CloudDriveRefused::notConnected();
        }
        $file = $this->json($response, CloudDriveRefused::unavailable());
        if (! is_string($file['id'] ?? null) || ! is_string($file['name'] ?? null) || ! is_string($file['mimeType'] ?? null) || ! is_string($file['webViewLink'] ?? null)) {
            return null;
        }
        $mime = (string) $file['mimeType'];

        return new CloudDriveItem((string) $file['id'], $mime === self::FOLDER ? 'folder' : 'file', (string) $file['name'], $mime, is_string($file['iconLink'] ?? null) ? (string) $file['iconLink'] : null, (string) $file['webViewLink']);
    }

    public function revoke(Secret $token): void
    {
        try {
            $this->http->asForm()->timeout(10)->connectTimeout(5)->post((string) $this->config['revoke_url'], ['token' => $token->reveal()]);
        } catch (Throwable) {
            Log::warning('drive.revoke_failed', ['event' => 'drive.revoke_failed']);
        }
    }

    private function ready(): void
    {
        if (! $this->available()) {
            throw CloudDriveRefused::unavailable();
        }
    }

    /**
     * @param  array<string, string>  $form
     * @return array<string, mixed>
     */
    private function post(string $url, array $form, CloudDriveRefused $onFailure): array
    {
        try {
            $response = $this->http->asForm()->acceptJson()->timeout(10)->connectTimeout(5)->post($url, $form);
        } catch (Throwable) {
            throw CloudDriveRefused::unavailable();
        }
        if ($response->status() >= 500) {
            throw CloudDriveRefused::unavailable();
        }

        return $this->json($response, $onFailure);
    }

    /** @return array<string, mixed> */
    private function json(Response $response, CloudDriveRefused $onFailure): array
    {
        $body = $response->successful() ? $response->json() : null;
        if (! is_array($body)) {
            throw $onFailure;
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * The ID token's claims after checking issuer, audience and expiry (TLS from the token endpoint
     * vouches for the rest), or null.
     *
     * @return array<string, mixed>|null
     */
    private function claims(string $idToken): ?array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        if (! is_array($claims)) {
            return null;
        }
        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];
        if (! in_array($claims['iss'] ?? null, (array) $this->config['issuers'], true)
            || ! in_array((string) $this->config['client_id'], $audiences, true)
            || ! is_numeric($claims['exp'] ?? null) || (int) $claims['exp'] < time() - 60) {
            return null;
        }

        /** @var array<string, mixed> $claims */
        return $claims;
    }

    /** @return list<string> */
    private static function scopes(mixed $scope): array
    {
        return is_string($scope) ? array_values(array_filter(explode(' ', trim($scope)), fn (string $s): bool => $s !== '')) : [];
    }
}
