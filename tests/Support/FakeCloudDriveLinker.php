<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Files\Domain\CloudDrive\CloudDriveAccess;
use App\Modules\Files\Domain\CloudDrive\CloudDriveGrant;
use App\Modules\Files\Domain\CloudDrive\CloudDriveItem;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Platform\Domain\Secret;
use DateTimeImmutable;

/**
 * Tests only: Google as the contract describes it. The authorization URL carries our state and PKCE
 * challenge; exchange() checks the verifier against that challenge (S256) like Google does, and hands
 * out the grant the test set up (scopes, account, domain). Items are what "Google's API" says.
 */
final class FakeCloudDriveLinker implements CloudDriveLinker
{
    public bool $available = true;

    /** @var list<string> */
    public array $scopes = ['https://www.googleapis.com/auth/drive.file', 'openid', 'email'];

    public ?string $email = 'tamas@ventureco.group';

    public ?string $domain = 'ventureco.group';

    public bool $honoured = true;

    /** @var array<string, CloudDriveItem> */
    public array $items = [];

    /** @var list<string> every token revoked at "Google" */
    public array $revoked = [];

    /** @var array<string, string> code → challenge (what the authorization request carried) */
    private array $challenges = [];

    private int $grants = 0;

    public function provider(): string
    {
        return 'google';
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function pickerConfig(): array
    {
        return ['client_id' => 'client-123.apps.googleusercontent.com', 'api_key' => 'picker-key', 'app_id' => '123456789'];
    }

    public function authorizationUrl(string $state, string $codeChallenge, ?string $loginHint): string
    {
        if (! $this->available) {
            throw CloudDriveRefused::unavailable();
        }
        $code = 'code-'.count($this->challenges);
        $this->challenges[$code] = $codeChallenge;

        return 'https://accounts.example.test/o/oauth2/v2/auth?'.http_build_query(['state' => $state, 'code_challenge' => $codeChallenge, 'code_challenge_method' => 'S256', 'scope' => 'https://www.googleapis.com/auth/drive.file openid email', 'fake_code' => $code]);
    }

    public function exchange(string $code, Secret $verifier): CloudDriveGrant
    {
        $expected = $this->challenges[$code] ?? null;
        $actual = rtrim(strtr(base64_encode(hash('sha256', $verifier->reveal(), true)), '+/', '-_'), '=');
        if ($expected === null || ! hash_equals($expected, $actual)) {
            throw CloudDriveRefused::handshake();
        }
        unset($this->challenges[$code]);
        $this->grants++;

        return new CloudDriveGrant(new Secret("refresh-{$this->grants}-".bin2hex(random_bytes(4))), $this->scopes, $this->email, true, $this->domain);
    }

    public function accessToken(Secret $refreshToken): CloudDriveAccess
    {
        if (! $this->honoured || in_array($refreshToken->reveal(), $this->revoked, true)) {
            throw CloudDriveRefused::notConnected();
        }

        return new CloudDriveAccess(new Secret('access-for-'.$refreshToken->reveal()), new DateTimeImmutable('+1 hour'), $this->scopes);
    }

    public function item(CloudDriveAccess $access, string $id): ?CloudDriveItem
    {
        return $this->items[$id] ?? null;
    }

    public function revoke(Secret $token): void
    {
        $this->revoked[] = $token->reveal();
    }

    /** @param  'file'|'folder'  $kind */
    public function put(string $id, string $name, string $kind = 'file', ?string $link = null, ?string $icon = null, string $mime = 'application/vnd.google-apps.document'): void
    {
        $this->items[$id] = new CloudDriveItem($id, $kind, $name, $kind === 'folder' ? 'application/vnd.google-apps.folder' : $mime,
            $icon ?? 'https://drive-thirdparty.googleusercontent.com/16/type/'.($kind === 'folder' ? 'application/vnd.google-apps.folder' : $mime),
            $link ?? ($kind === 'folder' ? "https://drive.google.com/drive/folders/{$id}" : "https://docs.google.com/document/d/{$id}/edit"));
    }
}
