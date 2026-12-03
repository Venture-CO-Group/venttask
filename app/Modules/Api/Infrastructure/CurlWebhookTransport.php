<?php

declare(strict_types=1);

namespace App\Modules\Api\Infrastructure;

use App\Modules\Api\Domain\Contracts\WebhookTransport;
use App\Modules\Api\Domain\PinnedRequest;
use App\Modules\Api\Domain\TransportResult;
use Illuminate\Support\Facades\Log;

/**
 * The live webhook sender (ADR-0021), on curl directly so every SSRF guard is explicit:
 *  - CURLOPT_RESOLVE pins host:port to the checked address — curl never resolves the name itself, so a
 *    second DNS answer (rebinding) is never used; TLS (SNI and the certificate) still checks the host name;
 *  - https only, also for redirects, and no redirect is followed (a 3xx is a failed attempt);
 *  - no proxy from the environment; 5 s for the whole exchange; at most 64 KB of the answer is read and
 *    nothing of it is kept.
 */
final class CurlWebhookTransport implements WebhookTransport
{
    public function available(): bool
    {
        return true;
    }

    public function post(PinnedRequest $request): TransportResult
    {
        $read = 0;
        $capped = false;
        $handle = curl_init();
        curl_setopt_array($handle, [
            ...self::options($request),
            CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$read, &$capped, $request): int {
                $read += strlen($chunk);
                if ($read > $request->maxReadBytes) {
                    $capped = true;

                    return 0; // stop reading: the status line is all that counts
                }

                return strlen($chunk);
            },
        ]);
        $started = hrtime(true);
        curl_exec($handle);
        $duration = (int) round((hrtime(true) - $started) / 1_000_000);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $connected = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        curl_close($handle);
        if ($connected !== '' && $connected !== $request->ip) {
            Log::warning('webhook_pin_mismatch', ['event' => 'webhook_pin_mismatch']);

            return TransportResult::failed('address_blocked', $duration);
        }

        if ($errno === 0 || ($capped && $errno === CURLE_WRITE_ERROR && $status > 0)) {
            return new TransportResult($status > 0 ? $status : null, $duration, $status > 0 ? null : 'network_failed');
        }

        return TransportResult::failed(self::error($errno), $duration);
    }

    /**
     * The request's curl options (without the write callback) — pure, so a test can assert each guard.
     *
     * @return array<int, mixed>
     */
    public static function options(PinnedRequest $request): array
    {
        $ip = str_contains($request->ip, ':') ? '['.$request->ip.']' : $request->ip;
        $headers = [];
        foreach ($request->headers as $name => $value) {
            $headers[] = $name.': '.$value;
        }
        $headers[] = 'Expect:'; // no 100-continue round trip

        return [
            CURLOPT_URL => $request->url,
            CURLOPT_RESOLVE => ["{$request->host}:{$request->port}:{$ip}"],
            // Any host, any port → the checked address: even a name curl spells differently never resolves on its own.
            CURLOPT_CONNECT_TO => ["::{$ip}:{$request->port}"],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $request->body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT_MS => $request->timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $request->timeoutMs,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADER => false,
            CURLOPT_NOSIGNAL => true,
        ];
    }

    private static function error(int $errno): string
    {
        return match ($errno) {
            CURLE_OPERATION_TIMEDOUT => 'timeout',
            CURLE_COULDNT_CONNECT => 'connection_failed',
            // 35 SSL_CONNECT_ERROR, 58 SSL_CERTPROBLEM, 59 SSL_CIPHER, 60 PEER_FAILED_VERIFICATION, 77 SSL_CACERT_BADFILE
            35, 58, 59, 60, 77 => 'tls_failed',
            default => 'network_failed',
        };
    }
}
