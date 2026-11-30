<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Application\Actions;

use App\Modules\Notifications\Domain\PushDevice;
use App\Modules\Notifications\Domain\PushEndpoint;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * M6.7 E5: a person's browsers that may receive a push (spec 23.7). One row per browser (its
 * endpoint), whoever is signed in there now owns it; the endpoint and the browser's keys stay
 * APP_KEY-encrypted (found by the endpoint's SHA-256) and never reach a log. Signing out forgets
 * the device of that session, an erased account forgets them all.
 */
final class ManagePushDevices
{
    /** The session's own devices: signing out forgets them (ForgetSignedOutDevices). */
    public const SESSION_KEY = 'push_devices';

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return string the device id (kept in the session, so signing out forgets it) */
    public function subscribe(string $sub, string $endpoint, string $p256dh, string $auth, string $locale): string
    {
        $hash = PushEndpoint::hash($endpoint);
        $values = [
            'sub' => $sub,
            'endpoint_encrypted' => Crypt::encryptString($endpoint),
            'keys_encrypted' => Crypt::encryptString(json_encode(['p256dh' => $p256dh, 'auth' => $auth], JSON_THROW_ON_ERROR)),
            'locale' => $locale,
        ];

        return $this->db->transaction(function () use ($sub, $hash, $values): string {
            $existing = $this->db->table('push_subscriptions')->where('endpoint_hash', $hash)->lockForUpdate()->first(['id', 'sub']);
            if ($existing !== null) {
                // The same browser: refreshed keys, and a new owner if someone else signed in there since.
                $this->db->table('push_subscriptions')->where('id', $existing->id)->update($values + ($existing->sub === $sub ? [] : ['last_used_at' => now(), 'test_requested_at' => null]));

                return (string) $existing->id;
            }
            $id = (string) Str::ulid();
            $this->db->table('push_subscriptions')->insert($values + ['id' => $id, 'endpoint_hash' => $hash, 'created_at' => now()]);
            // A bounded list per account: the oldest browsers go first.
            $max = max(1, (int) config('venttask.web_push.max_devices', 10));
            $stale = $this->db->table('push_subscriptions')->where('sub', $sub)->orderByDesc('created_at')->orderByDesc('id')->offset($max)->limit(100)->pluck('id')->all();
            if ($stale !== []) {
                $this->db->table('push_subscriptions')->whereIn('id', $stale)->delete();
            }
            Log::info('push.subscribed', ['event' => 'push.subscribed', 'device_id' => $id]);

            return $id;
        });
    }

    /** This browser stops (its owner only): true if there was one. */
    public function unsubscribe(string $sub, string $endpointHash): bool
    {
        return $this->db->table('push_subscriptions')->where('sub', $sub)->where('endpoint_hash', $endpointHash)->delete() > 0;
    }

    /** "Send test": the next fetch of this browser shows a test line. */
    public function requestTest(string $sub, string $endpointHash): ?string
    {
        $id = $this->db->table('push_subscriptions')->where('sub', $sub)->where('endpoint_hash', $endpointHash)->value('id');
        if ($id === null) {
            return null;
        }
        $this->db->table('push_subscriptions')->where('id', $id)->update(['test_requested_at' => now()]);

        return (string) $id;
    }

    /** @param  list<string>  $ids  the devices subscribed in a session that ends */
    public function forgetDevices(string $sub, array $ids): int
    {
        return $ids === [] ? 0 : $this->db->table('push_subscriptions')->where('sub', $sub)->whereIn('id', $ids)->delete();
    }

    public function forgetDevice(string $id): void
    {
        $this->db->table('push_subscriptions')->where('id', $id)->delete();
    }

    public function count(string $sub): int
    {
        return $this->db->table('push_subscriptions')->where('sub', $sub)->count();
    }

    public function forgetAccount(string $sub): void
    {
        $this->db->table('push_subscriptions')->where('sub', $sub)->delete();
    }

    /** @return list<PushDevice> the person's browsers, decrypted for sending (a row that cannot be read is dropped) */
    public function devices(string $sub, ?string $only = null): array
    {
        $out = [];
        $rows = $this->db->table('push_subscriptions')->where('sub', $sub)->when($only !== null, fn ($q) => $q->where('id', $only))
            ->get(['id', 'endpoint_encrypted', 'keys_encrypted']);
        foreach ($rows as $row) {
            try {
                $keys = json_decode(Crypt::decryptString((string) $row->keys_encrypted), true, 4, JSON_THROW_ON_ERROR);
                $out[] = new PushDevice((string) $row->id, Crypt::decryptString((string) $row->endpoint_encrypted), (string) ($keys['p256dh'] ?? ''), (string) ($keys['auth'] ?? ''));
            } catch (Throwable) {
                // APP_KEY rotated without the old key: the browser subscribes again on its next visit.
                $this->forgetDevice((string) $row->id);
            }
        }

        return $out;
    }
}
