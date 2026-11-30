<?php

declare(strict_types=1);

use App\Modules\Files\Domain\CloudDrive\CloudDriveAccess;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Files\Infrastructure\CloudDrive\GoogleDriveLinker;
use App\Modules\Platform\Domain\Secret;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Tests\TestCase;

uses(TestCase::class);

/*
 * M6.8 G1 — the live Google driver against a faked Google (no credentials exist yet, H38): the
 * authorization request asks for drive.file only, with PKCE S256, offline access and fresh consent,
 * never include_granted_scopes; the ID token from the token endpoint is checked for issuer, audience
 * and expiry; the Drive API is asked only for metadata; tokens travel in bodies and headers only.
 */
function gdConfig(array $over = []): array
{
    return [...(array) config('venttask.google_drive'), 'client_id' => 'cid.apps.googleusercontent.com', 'client_secret' => 'csecret', 'api_key' => 'akey', 'app_id' => '123', 'redirect_uri' => 'https://task.ventureco.app/integrations/google/callback', ...$over];
}

function gdIdToken(array $claims): string
{
    $b64 = fn (array $a) => rtrim(strtr(base64_encode((string) json_encode($a)), '+/', '-_'), '=');

    return $b64(['alg' => 'RS256']).'.'.$b64([...['iss' => 'https://accounts.google.com', 'aud' => 'cid.apps.googleusercontent.com', 'exp' => time() + 600, 'email' => 'Tamas@VentureCo.Group', 'email_verified' => true, 'hd' => 'ventureco.group'], ...$claims]).'.sig';
}

it('is unavailable until every credential is set', function () {
    expect((new GoogleDriveLinker(new Factory, gdConfig()))->available())->toBeTrue()
        ->and((new GoogleDriveLinker(new Factory, gdConfig(['api_key' => ''])))->available())->toBeFalse()
        ->and((new GoogleDriveLinker(new Factory, gdConfig(['client_secret' => null])))->available())->toBeFalse();
    expect(fn () => (new GoogleDriveLinker(new Factory, gdConfig(['app_id' => ''])))->pickerConfig())->toThrow(CloudDriveRefused::class);
});

it('asks for drive.file only, with PKCE S256, offline access and fresh consent', function () {
    $url = (new GoogleDriveLinker(new Factory, gdConfig()))->authorizationUrl('st4te', 'ch4llenge', null);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    expect($url)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?')
        ->and($q)->toMatchArray(['response_type' => 'code', 'state' => 'st4te', 'code_challenge' => 'ch4llenge', 'code_challenge_method' => 'S256', 'access_type' => 'offline', 'prompt' => 'consent', 'redirect_uri' => 'https://task.ventureco.app/integrations/google/callback'])
        ->and(explode(' ', $q['scope']))->toEqualCanonicalizing(['https://www.googleapis.com/auth/drive.file', 'openid', 'email'])
        ->and($q)->not->toHaveKey('include_granted_scopes')
        ->and($url)->not->toContain('csecret');
});

it('trades the code with the verifier and reads the account from the ID token', function () {
    $http = new Factory;
    $http->fake(['oauth2.googleapis.com/token' => $http->response(['access_token' => 'at', 'refresh_token' => 'rt', 'scope' => 'openid https://www.googleapis.com/auth/drive.file email', 'id_token' => gdIdToken([])])]);
    $grant = (new GoogleDriveLinker($http, gdConfig()))->exchange('the-code', new Secret('the-verifier'));
    expect($grant->refreshToken->reveal())->toBe('rt')->and($grant->email)->toBe('tamas@ventureco.group')->and($grant->domain)->toBe('ventureco.group')
        ->and($grant->scopes)->toContain('https://www.googleapis.com/auth/drive.file');
    $http->assertSent(fn (Request $r) => $r['code_verifier'] === 'the-verifier' && $r['grant_type'] === 'authorization_code' && $r['redirect_uri'] === 'https://task.ventureco.app/integrations/google/callback');
});

it('refuses an ID token for another client, from another issuer or expired — and revokes the grant', function (array $claims) {
    $http = new Factory;
    $http->fake(['oauth2.googleapis.com/token' => $http->response(['access_token' => 'at', 'refresh_token' => 'rt', 'scope' => 'https://www.googleapis.com/auth/drive.file', 'id_token' => gdIdToken($claims)]), 'oauth2.googleapis.com/revoke' => $http->response([])]);
    expect(fn () => (new GoogleDriveLinker($http, gdConfig()))->exchange('c', new Secret('v')))->toThrow(CloudDriveRefused::class);
    $http->assertSent(fn (Request $r) => str_contains($r->url(), '/revoke') && $r['token'] === 'rt');
})->with([
    'audience' => [['aud' => 'someone-else']],
    'issuer' => [['iss' => 'https://evil.example']],
    'expired' => [['exp' => time() - 3600]],
]);

it('refuses a code Google rejects, and a grant without a refresh token', function () {
    $http = new Factory;
    $http->fake(['oauth2.googleapis.com/token' => $http->sequence()->push(['error' => 'invalid_grant'], 400)->push(['access_token' => 'at', 'scope' => 'https://www.googleapis.com/auth/drive.file', 'id_token' => gdIdToken([])]), 'oauth2.googleapis.com/revoke' => $http->response([])]);
    $linker = new GoogleDriveLinker($http, gdConfig());
    expect(fn () => $linker->exchange('c', new Secret('v')))->toThrow(CloudDriveRefused::class)
        ->and(fn () => $linker->exchange('c', new Secret('v')))->toThrow(CloudDriveRefused::class);
});

it('mints an access token, and says "not connected" when Google no longer honours the grant', function () {
    $http = new Factory;
    $http->fake(['oauth2.googleapis.com/token' => $http->sequence()->push(['access_token' => 'fresh', 'expires_in' => 3599, 'scope' => 'https://www.googleapis.com/auth/drive.file'])->push(['error' => 'invalid_grant'], 400)]);
    $linker = new GoogleDriveLinker($http, gdConfig());
    expect($linker->accessToken(new Secret('rt'))->token->reveal())->toBe('fresh');
    try {
        $linker->accessToken(new Secret('rt'));
        expect(true)->toBeFalse();
    } catch (CloudDriveRefused $e) {
        expect($e->errorCode())->toBe('drive_not_connected');
    }
});

it('asks the Drive API only for metadata, with the bearer token, and maps a folder', function () {
    $http = new Factory;
    $http->fake([
        'www.googleapis.com/drive/v3/files/1Folder*' => $http->response(['id' => '1Folder', 'name' => 'Hero photos', 'mimeType' => 'application/vnd.google-apps.folder', 'iconLink' => 'https://drive-thirdparty.googleusercontent.com/16/type/application/vnd.google-apps.folder', 'webViewLink' => 'https://drive.google.com/drive/folders/1Folder']),
        'www.googleapis.com/drive/v3/files/1Gone*' => $http->response(['error' => []], 404),
    ]);
    $linker = new GoogleDriveLinker($http, gdConfig());
    $access = new CloudDriveAccess(new Secret('bearer-x'), new DateTimeImmutable('+1 hour'));
    $item = $linker->item($access, '1Folder');
    expect($item?->kind)->toBe('folder')->and($item?->webViewLink)->toBe('https://drive.google.com/drive/folders/1Folder')
        ->and($linker->item($access, '1Gone'))->toBeNull();
    $http->assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer bearer-x') && str_contains($r->url(), 'fields=id%2Cname%2CmimeType%2CiconLink%2CwebViewLink') && ! str_contains($r->url(), 'alt=media'));
});
