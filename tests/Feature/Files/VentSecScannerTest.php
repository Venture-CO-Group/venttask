<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\ScanStatus;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Files\Infrastructure\VentSec\Jcs;
use App\Modules\Files\Infrastructure\VentSec\VentSecScanner;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * H7: uploads are scanned on ventSec's Scan API. `clean`/`infected` only with a valid signature
 * about exactly these bytes; anything else is `unscanned` (downloadable as an attachment, no
 * preview, scanned again later). The key is derived from ventSec's vector seed.
 */
const SCANNED = "%PDF-1.4 sample\n";
const SCAN_KEY = 'ws/task/01JFILE';

beforeEach(function () {
    Cache::flush();
    config(['venttask.ventsec' => [...config('venttask.ventsec'),
        'token_url' => 'https://sso.test/oauth/token', 'client_id' => 'venttask-prod', 'client_secret' => 'secret',
        'scan_url' => 'https://sec.test:8443', 'keys_url' => 'https://sec.test:8443/.well-known/ventsec-verdict-keys.json',
    ]]);
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->storage->put(SCAN_KEY, SCANNED, 'application/pdf');
    $doc = json_decode((string) file_get_contents(base_path('tests/Fixtures/ventsec/scan-verdict.json')), true);
    $pair = sodium_crypto_sign_seed_keypair((string) hex2bin($doc['seed_hex']));
    $this->secret = sodium_crypto_sign_secretkey($pair);
    $this->public = sodium_crypto_sign_publickey($pair);
    $this->keyId = $doc['key_id'];
});

function signedFor(object $test, string $contents, array $override = []): array
{
    $payload = array_merge([
        'scan_id' => '01J9Z6Q7Y3X5R0K8ZC4M2T1H6B', 'key_id' => $test->keyId, 'ref' => 'venttask:'.substr(hash('sha256', $contents), 0, 32),
        'requester' => 'venttask', 'sha256' => hash('sha256', $contents), 'size' => strlen($contents), 'detected_type' => 'application/pdf',
        'verdict' => 'clean', 'binary_verdict' => 'clean', 'recommended_action' => 'allow', 'flagged' => false, 'profile' => 'member-upload',
        'steps' => [['step' => 'clamav', 'result' => 'clean']], 'engine_versions' => ['clamav' => '1.4.3'], 'stale_signatures' => false,
        'scanned_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
    ], $override);
    $signature = sodium_crypto_sign_detached("ventsec.scan-verdict.v1\n".Jcs::canonicalize(json_decode((string) json_encode($payload), false)), $test->secret);

    return [...$payload, 'signature' => rtrim(strtr(base64_encode($signature), '+/', '-_'), '=')];
}

function fakeSec(object $test, array $verdict, int $status = 200): void
{
    Http::swap(new Factory);
    Http::fake([
        'sso.test/*' => Http::response(['access_token' => 'tok.en.sig', 'expires_in' => 600]),
        'sec.test:8443/.well-known/*' => Http::response(['keys' => [['kid' => substr(hash('sha256', $test->public), 0, 16), 'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => rtrim(strtr(base64_encode($test->public), '+/', '-_'), '=')]]]),
        'sec.test:8443/scan/v1/files' => Http::response($verdict, $status),
    ]);
}

it('sends the raw bytes with the profile and a content-derived reference, and trusts a signed clean verdict', function () {
    fakeSec($this, signedFor($this, SCANNED));
    expect(app(VentSecScanner::class)->scan(SCAN_KEY))->toBe(ScanStatus::Clean);
    Http::assertSent(fn (Request $r): bool => ! str_ends_with($r->url(), '/scan/v1/files') || (
        $r->hasHeader('Authorization', 'Bearer tok.en.sig') && $r->hasHeader('X-VentSec-Profile', 'member-upload')
        && $r->hasHeader('X-VentSec-Ref', 'venttask:'.substr(hash('sha256', SCANNED), 0, 32)) && $r->hasHeader('Idempotency-Key')
        && $r->body() === SCANNED && ! str_contains(json_encode($r->headers()) ?: '', SCAN_KEY)));
});

it('quarantines on a signed infected verdict', function () {
    fakeSec($this, signedFor($this, SCANNED, ['verdict' => 'infected', 'binary_verdict' => 'infected', 'recommended_action' => 'reject', 'flagged' => true]));
    expect(app(VentSecScanner::class)->scan(SCAN_KEY))->toBe(ScanStatus::Infected);
});

it('leaves the file unscanned when the verdict cannot be trusted', function (Closure $verdict) {
    fakeSec($this, $verdict($this));
    expect(app(VentSecScanner::class)->scan(SCAN_KEY))->toBe(ScanStatus::Unscanned);
})->with([
    'forged' => [fn ($t) => [...signedFor($t, SCANNED), 'binary_verdict' => 'clean', 'flagged' => true]],
    'another file\'s verdict' => [fn ($t) => signedFor($t, 'other bytes')],
    'another profile' => [fn ($t) => signedFor($t, SCANNED, ['profile' => 'public-upload'])],
    'old' => [fn ($t) => signedFor($t, SCANNED, ['scanned_at' => now()->subHour()->utc()->format('Y-m-d\TH:i:s.v\Z')])],
    'stale signatures' => [fn ($t) => signedFor($t, SCANNED, ['stale_signatures' => true])],
    'unavailable' => [fn ($t) => signedFor($t, SCANNED, ['verdict' => 'unavailable', 'binary_verdict' => 'unavailable'])],
    'unscannable (binary clean, flagged)' => [fn ($t) => signedFor($t, SCANNED, ['verdict' => 'unscannable', 'flagged' => true])],
]);

it('leaves the file unscanned on errors, without a token, or over the synchronous limit', function () {
    fakeSec($this, ['error' => 'busy'], 503);
    expect(app(VentSecScanner::class)->scan(SCAN_KEY))->toBe(ScanStatus::Unscanned);

    config(['venttask.ventsec.scan_max_bytes' => 4]);
    fakeSec($this, signedFor($this, SCANNED));
    expect(app(VentSecScanner::class)->scan(SCAN_KEY))->toBe(ScanStatus::Unscanned);
    Http::assertNotSent(fn (Request $r): bool => str_ends_with($r->url(), '/scan/v1/files'));

    config(['venttask.ventsec.scan_max_bytes' => 25 * 1024 * 1024, 'venttask.ventsec.client_secret' => '']);
    Cache::flush();
    expect(app(VentSecScanner::class)->scan(SCAN_KEY))->toBe(ScanStatus::Unscanned);
});

it('is the driver when VENTSEC_SCAN_LIVE is on', function () {
    config(['venttask.drivers.malware_scanner' => 'ventsec']);
    app()->forgetInstance(MalwareScanner::class);
    expect(app(MalwareScanner::class))->toBeInstanceOf(VentSecScanner::class);
});
