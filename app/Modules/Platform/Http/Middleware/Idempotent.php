<?php

declare(strict_types=1);

namespace App\Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key (CLAUDE.md conventions, spec 17): the same key from the same account runs the
 * effect once and replays the first response; the same key with another payload is 409. Server
 * errors release the key so the client can retry. `idempotent:required` makes the header mandatory.
 * `idempotent:secret` (a response that carries a secret, e.g. a fresh invite link): the effect still
 * runs once, but the body is not kept — a replay answers 409 and the client asks again with a new key.
 */
final class Idempotent
{
    private const TTL_HOURS = 24;

    /** Longer than any request may run (php-fpm request_terminate_timeout is shorter). */
    private const LEASE_MINUTES = 10;

    public function __construct(private readonly ConnectionInterface $db) {}

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $key = $request->header('Idempotency-Key');
        $sub = $request->user()?->getAuthIdentifier();

        if ($key === null || $key === '') {
            return $mode === 'required'
                ? self::error(400, 'idempotency_key_required', 'An Idempotency-Key header is required.')
                : $next($request);
        }
        if (strlen($key) > 255 || preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
            return self::error(400, 'idempotency_key_invalid', 'The Idempotency-Key header is malformed.');
        }
        if (! is_string($sub) || $sub === '') {
            return $next($request);
        }

        $hash = self::requestHash($request);
        $this->releaseIfExpired($sub, $key);
        $id = (string) Str::ulid();
        $claimed = $this->db->affectingStatement(
            'insert into idempotency_keys (id, sub, key, method, path, request_hash, created_at, expires_at)
             values (?, ?, ?, ?, ?, ?, ?, ?)
             on conflict (sub, key) do nothing',
            [$id, $sub, $key, $request->method(), mb_substr($request->path(), 0, 255), $hash, now(), now()->addHours(self::TTL_HOURS)],
        ) === 1;

        if (! $claimed) {
            $existing = $this->db->table('idempotency_keys')->where('sub', $sub)->where('key', $key)->where('expires_at', '>', now())->first();
            if ($existing === null) {
                return self::error(409, 'idempotency_in_progress', 'A request with this Idempotency-Key is still running.');
            }
            if ($existing->status === null) {
                return self::error(409, 'idempotency_in_progress', 'A request with this Idempotency-Key is still running.');
            }
            if ($existing->request_hash !== $hash) {
                return self::error(409, 'idempotency_key_reused', 'This Idempotency-Key was used for a different request.');
            }

            if ($existing->response_body === null && $mode === 'secret') {
                return self::error(409, 'idempotency_not_replayable', 'This response held a secret and is not kept; send a new request.');
            }

            /** @var array<string, string> $headers */
            $headers = json_decode((string) $existing->response_headers, true) ?: [];

            return new Response((string) $existing->response_body, (int) $existing->status, [...$headers, 'Idempotency-Replayed' => 'true']);
        }

        $response = $next($request);

        if ($response->getStatusCode() >= 500) {
            $this->db->table('idempotency_keys')->where('id', $id)->delete();

            return $response;
        }

        $this->db->table('idempotency_keys')->where('id', $id)->update([
            'status' => $response->getStatusCode(),
            'response_body' => $mode === 'secret' ? null : (string) $response->getContent(),
            'response_headers' => json_encode(array_filter([
                'Content-Type' => $response->headers->get('Content-Type'),
                'Location' => $response->headers->get('Location'),
            ])),
        ]);

        return $response;
    }

    /** The exact request: method, path, raw body and uploaded files (a re-ordered body is another request). */
    private static function requestHash(Request $request): string
    {
        $files = [];
        foreach ($request->allFiles() as $name => $file) {
            foreach (is_array($file) ? $file : [$file] as $i => $one) {
                $files[] = $name.'.'.$i.':'.hash_file('sha256', $one->getRealPath());
            }
        }

        return hash('sha256', implode("\n", [$request->method(), $request->path(), $request->getContent(), ...$files]));
    }

    /** Keys live 24 h; a claim still "running" after the lease belonged to a crashed process. */
    private function releaseIfExpired(string $sub, string $key): void
    {
        $this->db->table('idempotency_keys')->where('sub', $sub)->where('key', $key)
            ->where(fn ($q) => $q->where('expires_at', '<=', now())
                ->orWhere(fn ($q) => $q->whereNull('status')->where('created_at', '<=', now()->subMinutes(self::LEASE_MINUTES))))
            ->delete();
    }

    private static function error(int $status, string $code, string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message, 'errors' => (object) [], 'code' => $code], $status);
    }
}
