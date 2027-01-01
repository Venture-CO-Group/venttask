<?php

declare(strict_types=1);

namespace App\Modules\Import\Infrastructure;

use App\Modules\Import\Domain\SecretToken;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Log;

/** SSRF: a file comes over https only, only from the hosts named in the config, with no redirect followed. */
final class AttachmentDownload
{
    public function __construct(
        private readonly Factory $http,
        /** @var list<string> */
        private readonly array $hosts,
    ) {}

    /** @param  string|null  $tokenHost  the one host that gets the token; a presigned storage URL must not */
    public function get(string $url, int $maxBytes, ?SecretToken $token = null, ?string $tokenHost = null): ?string
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! in_array($host, $this->hosts, true) || isset($parts['user']) || isset($parts['port'])) {
            Log::warning('import.download_refused', ['event' => 'import.download_refused', 'host' => $host]);

            return null;
        }

        try {
            // The body is cut off as soon as it passes the limit — announced or not — so memory stays bounded.
            $request = $this->http->withOptions(self::atMost($maxBytes))->timeout(60);
            $response = ($token !== null && $host === $tokenHost ? $request->withToken($token->reveal()) : $request)->get($url);
        } catch (\Throwable) {
            return null; // nothing reported: the exception would carry the signed URL
        }
        if (! $response->successful() || strlen($response->body()) > $maxBytes) {
            return null;
        }

        return $response->body();
    }

    /**
     * Client options that stop an answer at a size. It is not unpacked: a small gzip could hold far more.
     *
     * @return array<string, mixed>
     */
    public static function atMost(int $maxBytes): array
    {
        return [
            'allow_redirects' => false,
            'decode_content' => false,
            'on_headers' => function ($response) use ($maxBytes): void {
                if ((int) ($response->getHeaderLine('Content-Length') ?: 0) > $maxBytes) {
                    throw new \RuntimeException('too large');
                }
            },
            'progress' => function ($total, $downloaded) use ($maxBytes): void {
                if ($downloaded > $maxBytes) {
                    throw new \RuntimeException('too large');
                }
            },
        ];
    }
}
