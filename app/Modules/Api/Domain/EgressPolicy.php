<?php

declare(strict_types=1);

namespace App\Modules\Api\Domain;

/**
 * ADR-0021 SSRF rule — where the server may send a webhook. Checked when an endpoint is saved AND before
 * every delivery (SafeHttpClient), on the URL and on every address its host resolves to:
 *
 *  - https only, port 443 or 8443, no userinfo, no fragment, a host name (never an IP literal, also not
 *    the decimal / hex / octal spellings of one), not a local name (localhost, *.local, *.internal…);
 *  - every resolved address public: no loopback, private (RFC 1918), link-local (169.254/16, the cloud
 *    metadata address included), CGNAT (100.64/10), 0/8, multicast, reserved or documentation range;
 *    in IPv6 only global unicast (2000::/3) outside the special ranges, and an IPv4-mapped address
 *    judged by the IPv4 address inside it.
 */
final class EgressPolicy
{
    public const PORTS = [443, 8443];

    public const MAX_URL = 2048;

    /** Names that only ever mean "this machine" or "this network" — a convenience; the address check is the guard. */
    private const LOCAL_SUFFIXES = ['localhost', 'local', 'internal', 'localdomain', 'home.arpa', 'lan', 'intranet', 'corp'];

    /** IPv4 ranges never reachable from a webhook. */
    private const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** IPv6 ranges inside 2000::/3 that are still not public (documentation, 6to4, Teredo / IETF, ORCHID…). */
    private const BLOCKED_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    /**
     * @return array{host: string, port: int} the host (lower-case, ASCII) and the effective port
     *
     * @throws WebhookUrlRejected
     */
    public static function url(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_URL || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw WebhookUrlRejected::because('invalid');
        }
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw WebhookUrlRejected::because('invalid');
        }
        if (strtolower($parts['scheme']) !== 'https') {
            throw WebhookUrlRejected::because('https');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw WebhookUrlRejected::because('invalid');
        }
        $port = $parts['port'] ?? 443;
        if (! in_array($port, self::PORTS, true)) {
            throw WebhookUrlRejected::because('port');
        }
        $host = strtolower($parts['host']);
        if (str_starts_with($host, '[') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw WebhookUrlRejected::because('ip_literal');
        }
        // An internationalised name only in its ASCII (punycode) form: the address checked and pinned and the
        // name curl connects to must be the very same string (security review B2).
        if (preg_match('/[^\x20-\x7e]/', $url) === 1) {
            throw WebhookUrlRejected::because('invalid');
        }
        // A DNS name of at least two labels whose last label starts with a letter: this refuses every
        // numeric spelling of an address (2130706433, 0x7f.1, 0177.0.0.1) without parsing them.
        if (strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) !== 1) {
            throw WebhookUrlRejected::because(preg_match('/^[0-9a-fx.]+$/', $host) === 1 ? 'ip_literal' : 'invalid');
        }
        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                throw WebhookUrlRejected::because('private');
            }
        }

        return ['host' => $host, 'port' => $port];
    }

    /** Whether one resolved address may be connected to. */
    public static function publicAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            return ! self::inAny($packed, self::BLOCKED_V4);
        }
        // IPv4-mapped (::ffff:a.b.c.d): judged by the IPv4 address it carries.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return self::publicAddress((string) inet_ntop(substr($packed, 12)));
        }
        // Global unicast only (2000::/3) — loopback, ::, ULA, link-local, multicast, NAT64… are outside it.
        if ((ord($packed[0]) & 0xE0) !== 0x20) {
            return false;
        }

        return ! self::inAny($packed, self::BLOCKED_V6);
    }

    /** @param list<string> $cidrs */
    private static function inAny(string $packed, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            [$base, $bits] = explode('/', $cidr);
            $net = (string) inet_pton($base);
            if (strlen($net) !== strlen($packed)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
