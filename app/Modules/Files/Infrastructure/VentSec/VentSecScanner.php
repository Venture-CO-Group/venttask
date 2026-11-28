<?php

declare(strict_types=1);

namespace App\Modules\Files\Infrastructure\VentSec;

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Domain\Contracts\MalwareScanner;
use App\Modules\Files\Domain\ScanStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * ventSec's synchronous Scan API (`POST /scan/v1/files`, profile `member-upload`). `clean` and
 * `infected` only when the verdict's Ed25519 signature is valid under ventSec's published key AND
 * it is about exactly these bytes (sha256, size, ref, profile) AND it is fresh. Everything else —
 * timeout, 4xx/5xx, no token, bad signature, stale signatures, a file over the synchronous limit —
 * is `unscanned`: downloadable as an attachment, never previewed, tried again by `files:rescan`.
 * No file name leaves ventTask; the reference is derived from the content hash.
 */
final class VentSecScanner implements MalwareScanner
{
    public function __construct(
        private readonly FileStorage $storage,
        private readonly ServiceTokenProvider $tokens,
        private readonly VerdictKeyStore $keys,
        private readonly VerdictVerifier $verifier,
    ) {}

    public function scan(string $storageKey): ScanStatus
    {
        $base = rtrim((string) config('venttask.ventsec.scan_url'), '/');
        if ($base === '' || ! SecureUrl::ok($base)) {
            return $this->unscanned('not_configured');
        }
        $stat = $this->storage->stat($storageKey);
        if ($stat === null) {
            return $this->unscanned('missing');
        }
        if ($stat['bytes'] > (int) config('venttask.ventsec.scan_max_bytes')) {
            return $this->unscanned('too_large'); // the asynchronous route of ventSec does not exist yet
        }
        $token = $this->tokens->token();
        if ($token === null) {
            return $this->unscanned('no_token');
        }
        $contents = $this->storage->get($storageKey);
        $sha256 = hash('sha256', $contents);
        $ref = 'venttask:'.substr($sha256, 0, 32);

        try {
            $response = Http::withToken($token)
                ->withHeaders(['X-VentSec-Profile' => (string) config('venttask.ventsec.scan_profile'), 'X-VentSec-Ref' => $ref, 'Idempotency-Key' => 'vt-scan-'.Str::uuid()])
                ->withBody($contents, 'application/octet-stream')
                ->timeout((int) config('venttask.ventsec.scan_timeout'))->connectTimeout(5)
                ->withOptions(['allow_redirects' => false])
                ->post($base.'/scan/v1/files');
        } catch (Throwable $e) {
            return $this->unscanned('request_failed', ['error' => $e::class]);
        }
        if ($response->status() === 401) {
            $this->tokens->forget();
        }
        if ($response->status() !== 200) {
            return $this->unscanned('http_status', ['status' => $response->status()]);
        }
        $verdict = json_decode($response->body(), false);

        return $verdict instanceof stdClass ? $this->interpret($verdict, $sha256, strlen($contents), $ref) : $this->unscanned('unreadable');
    }

    private function interpret(stdClass $verdict, string $sha256, int $size, string $ref): ScanStatus
    {
        $keyId = $verdict->key_id ?? null;
        $publicKey = is_string($keyId) ? $this->keys->find($keyId) : null;
        if ($publicKey === null) {
            return $this->unscanned('unknown_key');
        }
        if (! $this->verifier->verify($verdict, $publicKey)) {
            return $this->unscanned('bad_signature');
        }
        // A valid signature — but for these bytes? Guards against replaying another file's verdict.
        if (($verdict->sha256 ?? null) !== $sha256 || ($verdict->size ?? null) !== $size
            || ($verdict->ref ?? null) !== $ref || ($verdict->profile ?? null) !== config('venttask.ventsec.scan_profile')) {
            return $this->unscanned('not_this_file');
        }
        if (! $this->fresh($verdict->scanned_at ?? null)) {
            return $this->unscanned('stale_verdict');
        }
        $binary = $verdict->binary_verdict ?? null;
        if ($binary === 'clean' && ($verdict->stale_signatures ?? false) !== false) {
            return $this->unscanned('stale_signatures'); // an infected verdict stays infected
        }

        // `clean` means looked at and found clean: an unscannable file (e.g. an encrypted archive)
        // comes as binary clean but flagged, and must not be previewed (rule 9).
        if ($binary === 'clean' && (($verdict->verdict ?? null) !== 'clean' || ($verdict->flagged ?? true) !== false)) {
            return $this->unscanned('flagged');
        }

        return match ($binary) {
            'clean' => ScanStatus::Clean,
            'infected' => ScanStatus::Infected,
            default => $this->unscanned('unavailable'),
        };
    }

    private function fresh(mixed $scannedAt): bool
    {
        if (! is_string($scannedAt)) {
            return false;
        }

        try {
            $age = now()->getTimestamp() - Carbon::parse($scannedAt)->getTimestamp();
        } catch (Throwable) {
            return false;
        }

        return $age <= (int) config('venttask.ventsec.verdict_max_age') && $age >= -60;
    }

    /** @param  array<string, scalar>  $context */
    private function unscanned(string $reason, array $context = []): ScanStatus
    {
        Log::warning('ventsec.unscanned', ['event' => 'ventsec.unscanned', 'reason' => $reason, ...$context]);

        return ScanStatus::Unscanned;
    }
}
