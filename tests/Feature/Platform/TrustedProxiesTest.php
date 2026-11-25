<?php

declare(strict_types=1);

use App\Modules\Platform\Providers\PlatformServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

function clientIpBehind(string $remoteAddr, string $forwardedFor): string
{
    $request = Request::create('/up', 'GET', server: [
        'REMOTE_ADDR' => $remoteAddr,
        'HTTP_X_FORWARDED_FOR' => $forwardedFor,
    ]);

    $seen = '';
    app(TrustProxies::class)->handle($request, function (Request $r) use (&$seen): Response {
        $seen = (string) $r->ip();

        return new Response;
    });

    return $seen;
}

afterEach(fn () => Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR));

it('trusts no proxy by default, so X-Forwarded-For cannot spoof the client IP', function () {
    config(['trustedproxy.proxies' => null]);

    expect(clientIpBehind('10.1.2.3', '203.0.113.7'))->toBe('10.1.2.3');
});

it('reads the trusted proxy ranges from config, so the throttle keys on the real client behind Caddy', function () {
    config(['trustedproxy.proxies' => ['10.0.0.0/8']]);

    expect(clientIpBehind('10.1.2.3', '203.0.113.7'))->toBe('203.0.113.7');
    expect(clientIpBehind('198.51.100.9', '203.0.113.7'))->toBe('198.51.100.9');
});

it('trusts no proxy out of the box and leaves TRUSTED_PROXIES empty in .env.example', function () {
    expect(config('trustedproxy.proxies'))->toBeNull();
    expect(file_get_contents(base_path('.env.example')))->toMatch('/^TRUSTED_PROXIES=$/m');
});

it('cannot dodge the ops throttle by rotating X-Forwarded-For through the real HTTP stack', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1']);

    foreach (range(1, 30) as $i) {
        $this->getJson('/up/integrations', ['Authorization' => 'Bearer guess', 'X-Forwarded-For' => "203.0.113.{$i}"]);
    }

    $this->getJson('/up/integrations', ['Authorization' => 'Bearer guess', 'X-Forwarded-For' => '198.51.100.1'])
        ->assertTooManyRequests();
});

it('refuses a wildcard TRUSTED_PROXIES at boot', function (mixed $value) {
    expect(fn () => PlatformServiceProvider::assertSafeTrustedProxies($value))->toThrow(RuntimeException::class);
})->with(['*', '**', ' * ', '10.0.0.0/8,*', [['10.0.0.0/8', '**']], '0.0.0.0/0', '::/0', 'REMOTE_ADDR', 'PRIVATE_SUBNETS', '10.0.0.0/33', 'caddy', '10.0.0.0/8,', [[['nested']]]]);

it('accepts an empty or CIDR TRUSTED_PROXIES', function (mixed $value) {
    PlatformServiceProvider::assertSafeTrustedProxies($value);
    expect(true)->toBeTrue();
})->with([null, '', '10.0.0.0/8', '10.0.0.0/8, 192.168.0.0/16', '203.0.113.4', 'fd00::/8', [['10.0.0.0/8']]]);
