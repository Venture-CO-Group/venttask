<?php

declare(strict_types=1);

use App\Modules\Platform\Infrastructure\JwksServiceTokens;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

/*
 * H36: a ventSSO service token is accepted only when RS256-signed by a key of ventSSO's JWKS, from
 * ventSSO, for this app's internal API, unexpired; the caller is its client_id with its scopes.
 */
beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $this->pem);
    $d = openssl_pkey_get_details($key)['rsa'];
    $b64 = fn (string $v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    config(['venttask.ventsso.base_url' => 'https://sso.test', 'venttask.internal_api.issuer' => 'https://sso.test', 'venttask.internal_api.audience' => 'https://task.test']);
    cache()->forget('ventsso-jwks');
    Http::fake(['sso.test/.well-known/jwks.json' => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($d['n']), 'e' => $b64($d['e'])]]])]);
    $this->token = fn (array $over = []) => JWT::encode([
        'iss' => 'https://sso.test', 'aud' => 'https://task.test', 'exp' => time() + 600, 'iat' => time(),
        'client_id' => 'venthub-client', 'client_kind' => 'm2m', 'scopes' => ['venttask.internal.read'], ...$over,
    ], $this->pem, 'RS256', 'k1');
});

it('names the calling service and its scopes for a valid token', function () {
    $caller = app(JwksServiceTokens::class)->caller(($this->token)());

    expect($caller?->clientId)->toBe('venthub-client')->and($caller?->can('venttask.internal.read'))->toBeTrue();
});

it('knows no caller for another issuer, another audience, an expired or a forged token', function (array $over) {
    expect(app(JwksServiceTokens::class)->caller(($this->token)($over)))->toBeNull();
})->with([
    'issuer' => [['iss' => 'https://evil.test']],
    'audience' => [['aud' => 'https://other.test']],
    'expired' => [['exp' => time() - 120]],
    'no client' => [['client_id' => null]],
]);

it('refuses an unsigned (alg none) or HS256 token', function () {
    $header = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
    $body = rtrim(strtr(base64_encode(json_encode(['iss' => 'https://sso.test', 'aud' => 'https://task.test', 'exp' => time() + 600, 'client_id' => 'x', 'scopes' => ['venttask.internal.read']])), '+/', '-_'), '=');

    expect(app(JwksServiceTokens::class)->caller("{$header}.{$body}."))->toBeNull()
        ->and(app(JwksServiceTokens::class)->caller(JWT::encode(['iss' => 'https://sso.test', 'aud' => 'https://task.test', 'exp' => time() + 600, 'client_id' => 'x'], 'a-shared-secret-of-at-least-32-bytes!!', 'HS256', 'k1')))->toBeNull();
});
