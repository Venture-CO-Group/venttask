<?php

declare(strict_types=1);

use App\Modules\Api\Domain\EgressPolicy;
use App\Modules\Api\Domain\PinnedRequest;
use App\Modules\Api\Domain\WebhookUrlRejected;
use App\Modules\Api\Infrastructure\CurlWebhookTransport;
use App\Modules\Api\Infrastructure\SafeHttpClient;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeWebhookTransport;
use Tests\TestCase;

uses(TestCase::class);

/*
 * ADR-0021 SSRF matrix: the URL rule (on save and at delivery) and the address rule (every resolved
 * A / AAAA), IP pinning and no redirects.
 */
dataset('refused urls', [
    'http' => ['http://hooks.example.com/x', 'https'],
    'ftp' => ['ftp://hooks.example.com/x', 'https'],
    'port 80' => ['https://hooks.example.com:80/x', 'port'],
    'port 8080' => ['https://hooks.example.com:8080/x', 'port'],
    'port 22' => ['https://hooks.example.com:22/x', 'port'],
    'localhost' => ['https://localhost/x', 'invalid'],
    'sub.localhost' => ['https://api.localhost/x', 'private'],
    '.internal' => ['https://meili.internal/x', 'private'],
    '.local' => ['https://printer.local/x', 'private'],
    'ipv4 literal' => ['https://10.0.0.5/hook', 'ip_literal'],
    'loopback literal' => ['https://127.0.0.1/hook', 'ip_literal'],
    'metadata literal' => ['https://169.254.169.254/latest/meta-data', 'ip_literal'],
    'ipv6 literal' => ['https://[::1]/hook', 'ip_literal'],
    'mapped literal' => ['https://[::ffff:127.0.0.1]/hook', 'ip_literal'],
    'decimal ip' => ['https://2130706433/hook', 'ip_literal'],
    'hex ip' => ['https://0x7f.0x0.0x0.0x1/hook', 'ip_literal'],
    'userinfo' => ['https://user:pass@hooks.example.com/x', 'invalid'],
    'fragment' => ['https://hooks.example.com/x#frag', 'invalid'],
    'single label' => ['https://intranethost/x', 'invalid'],
    'spaces' => ['https://hooks.example.com/a b', 'invalid'],
    'empty' => ['', 'invalid'],
    // B2: an internationalised name only as punycode — the checked and the connected name are one string.
    'unicode host' => ['https://faß.example/hook', 'invalid'],
]);

it('refuses the URL', function (string $url, string $reason) {
    expect(fn () => EgressPolicy::url($url))->toThrow(function (WebhookUrlRejected $e) use ($reason) {
        expect($e->reason)->toBe($reason)
            ->and($e->errorCode())->toBe('webhook_url_rejected')
            ->and($e->errors())->toBe(['url' => ["webhooks.errors.url_{$reason}"]]);
    });
})->with('refused urls');

it('accepts https on 443 and 8443 with a public name', function () {
    expect(EgressPolicy::url('https://hooks.example.com/hooks/catch/123/abc?x=1'))->toBe(['host' => 'hooks.example.com', 'port' => 443])
        ->and(EgressPolicy::url('HTTPS://API.Acme.io:8443/ventTask'))->toBe(['host' => 'api.acme.io', 'port' => 8443]);
});

dataset('blocked addresses', [
    '0.0.0.0', '10.1.2.3', '100.64.0.1', '100.127.255.254', '127.0.0.1', '169.254.169.254', '172.16.0.1', '172.31.255.255',
    '192.168.1.1', '192.0.2.10', '198.18.0.1', '203.0.113.9', '224.0.0.1', '255.255.255.255',
    '::', '::1', 'fc00::1', 'fd12:3456::1', 'fe80::1', 'ff02::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:169.254.169.254',
    '64:ff9b::a00:1', '2001:db8::1', '2002:a00:1::1', 'not-an-ip',
]);

it('refuses a non-public address', function (string $ip) {
    expect(EgressPolicy::publicAddress($ip))->toBeFalse();
})->with('blocked addresses');

it('allows public addresses, an IPv4-mapped public one included', function () {
    foreach (['93.184.216.34', '8.8.8.8', '172.32.0.1', '100.128.0.1', '2606:4700::6810:84e5', '::ffff:93.184.216.34'] as $ip) {
        expect(EgressPolicy::publicAddress($ip))->toBeTrue($ip);
    }
});

it('refuses a name when any one of its addresses is private, and pins the checked address', function () {
    $dns = (new FakeDnsResolver)
        ->set('mixed.example.com', ['93.184.216.34', '10.0.0.7'])
        ->set('nowhere.example.com', [])
        ->set('ok.example.com', ['93.184.216.34', '2606:4700::6810:84e5']);
    $transport = new FakeWebhookTransport;
    $client = new SafeHttpClient($dns, $transport);

    expect(fn () => $client->check('https://mixed.example.com/x'))->toThrow(WebhookUrlRejected::class)
        ->and(fn () => $client->check('https://nowhere.example.com/x'))->toThrow(WebhookUrlRejected::class);
    expect($client->post('https://mixed.example.com/x', [], '{}')->error)->toBe('address_blocked')
        ->and($client->post('https://nowhere.example.com/x', [], '{}')->error)->toBe('dns_failed')
        ->and($client->post('http://ok.example.com/x', [], '{}')->error)->toBe('url_rejected')
        ->and($transport->sent)->toBe([]);

    $client->post('https://ok.example.com/x', ['X-A' => 'b'], '{"a":1}');
    expect($transport->sent)->toHaveCount(1)
        ->and($transport->sent[0]->ip)->toBe('93.184.216.34')
        ->and($transport->sent[0]->host)->toBe('ok.example.com')
        ->and($transport->sent[0]->timeoutMs)->toBe(5000)
        ->and($transport->sent[0]->maxReadBytes)->toBe(65536);
});

it('re-checks at delivery: a name that rebinds to a private address after saving is never contacted', function () {
    $dns = (new FakeDnsResolver)->set('rebind.example.com', ['93.184.216.34'], ['127.0.0.1']);
    $transport = new FakeWebhookTransport;
    $client = new SafeHttpClient($dns, $transport);

    $client->check('https://rebind.example.com/hook'); // saved while it pointed outside
    expect($client->post('https://rebind.example.com/hook', [], '{}')->error)->toBe('address_blocked')
        ->and($transport->sent)->toBe([]);
});

it('sends nothing while the egress is off (Null driver)', function () {
    $transport = new FakeWebhookTransport(live: false);
    $client = new SafeHttpClient((new FakeDnsResolver)->set('ok.example.com', ['93.184.216.34']), $transport);

    expect($client->post('https://ok.example.com/x', [], '{}')->error)->toBe('egress_off')
        ->and($transport->sent)->toBe([]);
});

it('pins curl to the checked address with TLS on the name, https only, no redirects, no proxy, 5 s', function () {
    $v4 = CurlWebhookTransport::options(new PinnedRequest('https://ok.example.com:8443/x', 'ok.example.com', 8443, '93.184.216.34', ['X-A' => 'b'], '{}'));
    $v6 = CurlWebhookTransport::options(new PinnedRequest('https://ok.example.com/x', 'ok.example.com', 443, '2606:4700::6810:84e5', [], '{}'));

    expect($v4[CURLOPT_RESOLVE])->toBe(['ok.example.com:8443:93.184.216.34'])
        ->and($v6[CURLOPT_RESOLVE])->toBe(['ok.example.com:443:[2606:4700::6810:84e5]'])
        ->and($v4[CURLOPT_CONNECT_TO])->toBe(['::93.184.216.34:8443'])
        ->and($v6[CURLOPT_CONNECT_TO])->toBe(['::[2606:4700::6810:84e5]:443'])
        ->and($v4[CURLOPT_FOLLOWLOCATION])->toBeFalse()
        ->and($v4[CURLOPT_MAXREDIRS])->toBe(0)
        ->and($v4[CURLOPT_PROTOCOLS])->toBe(CURLPROTO_HTTPS)
        ->and($v4[CURLOPT_REDIR_PROTOCOLS])->toBe(CURLPROTO_HTTPS)
        ->and($v4[CURLOPT_PROXY])->toBe('')
        ->and($v4[CURLOPT_NOPROXY])->toBe('*')
        ->and($v4[CURLOPT_SSL_VERIFYPEER])->toBeTrue()
        ->and($v4[CURLOPT_SSL_VERIFYHOST])->toBe(2)
        ->and($v4[CURLOPT_TIMEOUT_MS])->toBe(5000)
        ->and($v4[CURLOPT_HTTPHEADER])->toContain('X-A: b');
});
