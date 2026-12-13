<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\VentPayClient;
use App\Modules\Billing\Domain\EntitlementsFetch;
use App\Modules\Billing\Domain\EntitlementsSnapshot;
use App\Modules\Billing\Domain\VentPayRefused;
use App\Modules\Billing\Domain\VentPayUnavailable;
use DateTimeImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ventPay /v1 over HTTPS with a ventSSO service token (ventPay docs/openapi/ventpay-v1.yaml). Never
 * follows a redirect (the answer would no longer be ventPay's); a 401 forgets the cached token.
 * Response bodies are never logged: a checkout URL is a capability.
 */
final class HttpVentPayClient implements VentPayClient
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    public function __construct(private readonly VentPayTokenProvider $tokens) {}

    public function entitlements(string $customerRef, ?string $etag): EntitlementsFetch
    {
        $request = $this->request();
        if ($etag !== null && $etag !== '') {
            $request = $request->withHeaders(['If-None-Match' => $etag]);
        }
        $response = $this->send(fn () => $request->get($this->url('/entitlements'), ['customer_ref' => $customerRef]), [304, 404]);
        if ($response->status() === 304) {
            return EntitlementsFetch::notModified();
        }
        if ($response->status() === 404) {
            return EntitlementsFetch::notFound();
        }
        $body = $this->json($response);
        $access = $body['access'] ?? null;
        if (! is_string($access) || ! in_array($access, ['full', 'read_only', 'revoked'], true)) {
            throw new VentPayUnavailable('ventPay answered entitlements without a known access value.');
        }
        $features = [];
        foreach (is_array($body['features'] ?? null) ? $body['features'] : [] as $key => $value) {
            // null is UNLIMITED (kept as null), an integer is the limit; anything else is not an answer.
            if ($value === null || is_int($value)) {
                $features[(string) $key] = $value;
            }
        }
        $etagHeader = $response->header('ETag');

        return EntitlementsFetch::fresh(new EntitlementsSnapshot(
            plan: is_string($body['plan'] ?? null) ? $body['plan'] : null,
            status: is_string($body['status'] ?? null) ? $body['status'] : '',
            features: $features,
            access: $access,
            validUntil: $this->date($body['valid_until'] ?? null),
            etag: $etagHeader !== '' ? $etagHeader : (is_string($body['etag'] ?? null) ? '"'.$body['etag'].'"' : ''),
            cancelAtPeriodEnd: ($body['cancel_at_period_end'] ?? false) === true,
        ));
    }

    public function subscription(string $subscriptionId): ?array
    {
        if (preg_match(self::UUID, $subscriptionId) !== 1) {
            return null;
        }
        $response = $this->send(fn () => $this->request()->get($this->url('/subscriptions/'.$subscriptionId)), [404]);
        if ($response->status() === 404) {
            return null;
        }
        $data = $this->json($response)['data'] ?? null;
        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['plan_version_id'] ?? null) || ! is_string($data['state'] ?? null)) {
            throw new VentPayUnavailable('ventPay answered a subscription without its fields.');
        }

        return [
            'id' => $data['id'],
            'customer_ref' => is_string($data['customer_ref'] ?? null) ? $data['customer_ref'] : null,
            'plan_version_id' => $data['plan_version_id'],
            'state' => $data['state'],
            'cancel_at_period_end' => ($data['cancel_at_period_end'] ?? false) === true,
            'quantity' => is_int($data['quantity'] ?? null) && $data['quantity'] >= 1 ? $data['quantity'] : null,
        ];
    }

    public function changeQuantity(string $subscriptionId, int $quantity, string $idempotencyKey): ?int
    {
        $response = $this->send(fn () => $this->request($idempotencyKey)->patch($this->url('/subscriptions/'.rawurlencode($subscriptionId)), ['quantity' => $quantity]));
        $recorded = $this->json($response)['data']['quantity'] ?? null;

        return is_int($recorded) && $recorded >= 1 ? $recorded : null; // never the requested number: only ventPay says what it holds
    }

    public function checkout(array $body, string $idempotencyKey): array
    {
        $response = $this->send(fn () => $this->request($idempotencyKey)->post($this->url('/checkout-sessions'), $body));
        $data = $this->json($response)['data'] ?? null;
        if (! is_array($data) || ! is_string($data['subscription_id'] ?? null)) {
            throw new VentPayUnavailable('ventPay answered a checkout without its fields.');
        }

        return [
            'url' => self::address($data),
            'subscription_id' => $data['subscription_id'],
            'subscription_state' => is_string($data['subscription_state'] ?? null) ? $data['subscription_state'] : 'incomplete',
        ];
    }

    public function portal(string $customerRef, string $returnUrl, string $idempotencyKey): string
    {
        $response = $this->send(fn () => $this->request($idempotencyKey)->post($this->url('/billing-portal-sessions'), [
            'customer_ref' => $customerRef,
            'return_url' => $returnUrl,
        ]));
        $url = self::address($this->json($response)['data'] ?? null);
        if ($url === null) {
            throw new VentPayUnavailable('ventPay answered the card page without an https address.');
        }

        return $url;
    }

    /**
     * The page the browser goes to: ventPay's own `hosted_url` (v1.33.0, the /r/{token} link), and only when it
     * sent none (absent, null or empty) the provider's `url`, deprecated. A `hosted_url` that is there but not
     * https is no answer — it is not swapped for the provider's address. https only.
     */
    private static function address(mixed $data): ?string
    {
        if (! is_array($data)) {
            return null;
        }
        $hosted = $data['hosted_url'] ?? null;
        $address = is_string($hosted) && $hosted !== '' ? $hosted : ($data['url'] ?? null);

        return is_string($address) && self::allowed($address) ? $address : null;
    }

    /** https, no userinfo, and the exact origin (scheme + host + port, host case-insensitive) on `venttask.ventpay.hosted_origins`. */
    private static function allowed(string $address): bool
    {
        $origin = self::origin($address);
        if ($origin === null) {
            return false;
        }
        foreach ((array) config('venttask.ventpay.hosted_origins', []) as $entry) {
            if (is_string($entry) && self::origin(trim($entry)) === $origin) {
                return true;
            }
        }
        Log::warning('ventpay.hosted_page_origin_refused', ['event' => 'ventpay.hosted_page_origin_refused', 'host' => parse_url($address, PHP_URL_HOST)]);

        return false;
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $port = $parts['port'] ?? 443;

        return 'https://'.strtolower($parts['host']).($port === 443 ? '' : ':'.$port);
    }

    private function request(?string $idempotencyKey = null): PendingRequest
    {
        $request = Http::withToken($this->tokens->token())->acceptJson()
            ->timeout((int) config('venttask.ventpay.timeout', 5))
            ->connectTimeout((int) config('venttask.ventpay.connect_timeout', 3))
            ->withOptions(['allow_redirects' => false]);

        return $idempotencyKey === null ? $request : $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
    }

    /**
     * 2xx and the statuses the caller reads as a value go back; 401 forgets the token; any other 4xx is
     * a refusal with its problem type; a 5xx, a redirect or the network is "unavailable".
     *
     * @param  callable(): Response  $call
     * @param  list<int>  $values
     */
    private function send(callable $call, array $values = []): Response
    {
        try {
            $response = $call();
        } catch (VentPayUnavailable $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new VentPayUnavailable('ventPay did not answer ('.$e::class.').');
        }
        $status = $response->status();
        if ($status === 401) {
            $this->tokens->forget();
        }
        if ($response->successful() || in_array($status, $values, true)) {
            return $response;
        }
        if ($status >= 400 && $status < 500) {
            $type = $response->json('type');
            $problem = is_string($type) ? (string) preg_replace('/[^a-z0-9._:\/-]/i', '', substr($type, 0, 120)) : '';

            throw new VentPayRefused($status, basename($problem));
        }

        throw new VentPayUnavailable("ventPay answered {$status}.");
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $json = $response->json();
        if (! is_array($json)) {
            throw new VentPayUnavailable('ventPay answered without a JSON body.');
        }

        return $json;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function url(string $path): string
    {
        $base = rtrim((string) config('venttask.ventpay.base_url'), '/');
        if (! VentPayTokenProvider::secure($base)) {
            throw new VentPayUnavailable('The ventPay base URL must be https.');
        }

        return $base.'/v1'.$path;
    }
}
