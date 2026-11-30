<?php

declare(strict_types=1);

use App\Modules\Notifications\Application\Actions\SendPushes;
use App\Modules\Notifications\Domain\Contracts\PushSender;
use App\Modules\Notifications\Domain\Events\ReminderFired;
use App\Modules\Notifications\Domain\PushOutcome;
use App\Modules\Notifications\Infrastructure\NullPushSender;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.7 E5 (spec 23.7, Figma 136:16693 · 146:25502 + dev notes): a browser push per device, through the
 * existing service worker. The push carries nothing; the worker fetches a content-free, localised
 * line. Quiet hours, work days and focus hold it, out of office drops it, signing out unsubscribes.
 */
const PUSH_P256DH = 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM';
const PUSH_AUTH = 'tBHItJI5svbpez7KI4CCXg';

function pushEndpoint(string $id = 'device-a'): string
{
    return "https://fcm.googleapis.com/fcm/send/{$id}:APA91bH-secret-token";
}

function pushSubscribe(object $test, string $sub, string $device = 'device-a'): string
{
    $test->actingAs(Api::user($sub));

    return (string) $test->putJson('/api/v1/me/push/subscription', ['endpoint' => pushEndpoint($device), 'keys' => ['p256dh' => PUSH_P256DH, 'auth' => PUSH_AUTH]])
        ->assertOk()->json('data.device_id');
}

/** @return list<array<string, string>> what this browser's service worker would show now */
function pushLines(object $test, string $sub, string $device = 'device-a'): array
{
    $test->actingAs(Api::user($sub));

    return $test->getJson('/api/v1/me/push/lines', ['X-Push-Device' => hash('sha256', pushEndpoint($device))])->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')->json('data');
}

function runPushes(object $test, string $at): int
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => app(SendPushes::class)->run(DB::connection(), new DateTimeImmutable($at)));
}

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-26 10:00:00 UTC')); // a Thursday
    $this->push = new NullPushSender;
    $this->app->instance(PushSender::class, $this->push);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'])->assertCreated()->json('data');
    $this->task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Secret hero copy', 'project_id' => $this->project['id']])->assertCreated()->json('data');
    app(DrainOutbox::class)->handle(500);
    // No quiet hours unless a test sets them: 10:00 UTC is inside nobody's night here.
    $this->assign = function (string $sub): void {
        $this->actingAs(Api::user($this->t['owner']));
        $version = Api::inScope($this->ws, $this->t['owner'], fn () => (int) DB::table('tasks')->where('id', $this->task['id'])->value('version'));
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['assignee_sub' => $sub], Api::ifMatch($version))->assertOk();
        app(DrainOutbox::class)->handle(500);
    };
});

describe('subscriptions — E5', function () {
    it('keeps one row per browser, encrypted, and tells the page what it needs', function () {
        config(['venttask.web_push.public_key' => 'BPublicKeyForTests']);
        $id = pushSubscribe($this, $this->t['member']);
        expect(pushSubscribe($this, $this->t['member']))->toBe($id); // the same browser again

        $row = DB::table('push_subscriptions')->where('id', $id)->first();
        expect($row->sub)->toBe($this->t['member'])
            ->and($row->endpoint_hash)->toBe(hash('sha256', pushEndpoint()))
            ->and($row->endpoint_encrypted)->not->toContain('fcm.googleapis.com')
            ->and($row->keys_encrypted)->not->toContain(PUSH_AUTH)
            ->and(session('push_devices'))->toBe([$id]);
        $this->getJson('/api/v1/me/push')->assertOk()->assertJson(['data' => ['available' => true, 'public_key' => 'BPublicKeyForTests', 'devices' => 1]]);
    });

    it('takes only a known push service over https — never a URL of the client\'s choosing', function (string $endpoint) {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/push/subscription', ['endpoint' => $endpoint, 'keys' => ['p256dh' => PUSH_P256DH, 'auth' => PUSH_AUTH]])
            ->assertUnprocessable()->assertJsonValidationErrors('endpoint');
        expect(DB::table('push_subscriptions')->count())->toBe(0);
    })->with([
        'http' => 'http://fcm.googleapis.com/fcm/send/x',
        'internal host' => 'https://169.254.169.254/latest/meta-data',
        'look-alike' => 'https://fcm.googleapis.com.evil.test/fcm/send/x',
        'port' => 'https://fcm.googleapis.com:8443/fcm/send/x',
        'credentials' => 'https://user:pw@fcm.googleapis.com/fcm/send/x',
    ]);

    it('refuses malformed browser keys', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/push/subscription', ['endpoint' => pushEndpoint(), 'keys' => ['p256dh' => 'short', 'auth' => '<script>']])
            ->assertUnprocessable()->assertJsonValidationErrors(['keys.p256dh', 'keys.auth']);
    });

    it('lets the same browser move to whoever signs in there, and only its owner remove it', function () {
        $id = pushSubscribe($this, $this->t['member']);
        expect(pushSubscribe($this, $this->t['member2']))->toBe($id)
            ->and(DB::table('push_subscriptions')->where('id', $id)->value('sub'))->toBe($this->t['member2']);
        $this->actingAs(Api::user($this->t['member']));
        $this->deleteJson('/api/v1/me/push/subscription', ['endpoint' => pushEndpoint()])->assertNoContent();
        expect(DB::table('push_subscriptions')->count())->toBe(1); // not the member's any more
        $this->actingAs(Api::user($this->t['member2']));
        $this->deleteJson('/api/v1/me/push/subscription', ['endpoint' => pushEndpoint()])->assertNoContent();
        expect(DB::table('push_subscriptions')->count())->toBe(0);
    });

    it('unsubscribes this session\'s browser on sign-out (the erased account: AccountErasureTest)', function () {
        pushSubscribe($this, $this->t['member'], 'kept'); // another session's browser
        $this->flushSession();
        pushSubscribe($this, $this->t['member']);
        $this->post('/auth/logout')->assertRedirect();
        expect(DB::table('push_subscriptions')->where('sub', $this->t['member'])->pluck('endpoint_hash')->all())->toBe([hash('sha256', pushEndpoint('kept'))]);
    });

    it('keeps at most ten browsers per account, dropping the oldest', function () {
        foreach (range(1, 11) as $n) {
            $this->travel(1)->seconds();
            pushSubscribe($this, $this->t['member'], "d{$n}");
        }
        expect(DB::table('push_subscriptions')->where('sub', $this->t['member'])->count())->toBe(10)
            ->and(DB::table('push_subscriptions')->where('endpoint_hash', hash('sha256', pushEndpoint('d1')))->exists())->toBeFalse();
    });
});

describe('sending — E5', function () {
    it('wakes the browser and shows a line without any task content', function () {
        pushSubscribe($this, $this->t['member']);
        ($this->assign)($this->t['member']);

        expect(runPushes($this, '2026-11-26 10:00:00 UTC'))->toBe(1)
            ->and($this->push->sent)->toHaveCount(1)
            ->and(runPushes($this, '2026-11-26 10:01:00 UTC'))->toBe(0); // once

        $lines = pushLines($this, $this->t['member']);
        expect($lines)->toHaveCount(1)
            ->and($lines[0]['title'])->toBe('New assignment in Launch')
            ->and($lines[0]['body'])->toBe('Open to read — content stays in ventTask')
            ->and($lines[0]['url'])->toBe("/w/{$this->ws['slug']}?task={$this->task['id']}")
            ->and(json_encode($lines))->not->toContain('Secret hero copy');
        $this->travel(1)->seconds();
        expect(pushLines($this, $this->t['member']))->toBe([]); // this browser has shown it
    });

    it('never names a private project on the lock screen, and speaks the reader\'s language', function () {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['locale' => 'hu']);
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['visibility' => 'private']));
        pushSubscribe($this, $this->t['member']);
        ($this->assign)($this->t['member']);
        runPushes($this, '2026-11-26 10:00:00 UTC');

        expect(pushLines($this, $this->t['member'])[0]['title'])->toBe('Új feladat neked');
    });

    it('sums up many lines in one, with Russian plurals', function () {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['locale' => 'ru']);
        pushSubscribe($this, $this->t['member']);
        $this->actingAs(Api::user($this->t['owner']));
        foreach (range(1, 5) as $n) {
            $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => "T{$n}", 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member']])->assertCreated();
        }
        app(DrainOutbox::class)->handle(500);
        runPushes($this, '2026-11-26 10:00:00 UTC');

        expect(pushLines($this, $this->t['member']))->toBe([[
            'title' => '5 новых уведомлений в ventTask', 'body' => 'Откройте, чтобы прочитать — содержимое остаётся в ventTask',
            'url' => "/w/{$this->ws['slug']}/inbox", 'tag' => 'vt-more',
        ]]);
    });

    it('holds the push in quiet hours, in the person\'s own time zone', function (string $zone, string $held, string $free) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        pushSubscribe($this, $this->t['member']);
        $this->putJson('/api/v1/me/notification-settings', ['quiet' => ['enabled' => true, 'from' => '20:00', 'to' => '08:00'], 'workdays' => [1, 2, 3, 4, 5, 6, 7]])->assertOk();
        $this->travelTo(new DateTimeImmutable($held));
        ($this->assign)($this->t['member']);

        expect(runPushes($this, $held))->toBe(0)
            ->and(runPushes($this, (new DateTimeImmutable($free))->modify('-1 minute')->format(DATE_ATOM)))->toBe(0)
            ->and(runPushes($this, $free))->toBe(1);
    })->with([
        'Budapest' => ['Europe/Budapest', '2026-11-26 21:30:00 UTC', '2026-11-27 07:00:00 UTC'],
        'UTC' => ['UTC', '2026-11-26 21:30:00 UTC', '2026-11-27 08:00:00 UTC'],
        'Mexico City' => ['America/Mexico_City', '2026-11-27 03:00:00 UTC', '2026-11-27 14:00:00 UTC'],
    ]);

    it('waits for the next work day', function (string $zone, string $saturday, string $monday) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        pushSubscribe($this, $this->t['member']);
        $this->putJson('/api/v1/me/notification-settings', ['quiet' => ['enabled' => false], 'workdays' => [1, 2, 3, 4, 5]])->assertOk();
        $this->travelTo(new DateTimeImmutable($saturday));
        ($this->assign)($this->t['member']);

        expect(runPushes($this, $saturday))->toBe(0)
            ->and(runPushes($this, (new DateTimeImmutable($monday))->modify('-1 minute')->format(DATE_ATOM)))->toBe(0)
            ->and(runPushes($this, $monday))->toBe(1);
    })->with([
        'Budapest' => ['Europe/Budapest', '2026-11-28 12:00:00 UTC', '2026-11-29 23:00:00 UTC'],
        'UTC' => ['UTC', '2026-11-28 12:00:00 UTC', '2026-11-30 00:00:00 UTC'],
        'Mexico City' => ['America/Mexico_City', '2026-11-28 18:00:00 UTC', '2026-11-30 06:00:00 UTC'],
    ]);

    it('holds the push while the person focuses (M6.4 U7), like the e-mail', function () {
        pushSubscribe($this, $this->t['member']);
        $this->putJson('/api/v1/me/focus', ['phase' => 'focus', 'round' => 1, 'running' => true, 'left_seconds' => 1500])->assertOk();
        ($this->assign)($this->t['member']);

        expect(runPushes($this, '2026-11-26 10:10:00 UTC'))->toBe(0)
            ->and(runPushes($this, '2026-11-26 10:25:00 UTC'))->toBe(1);
    });

    it('sends nothing while out of office, nor about what the person cannot see, nor what they switched off', function () {
        pushSubscribe($this, $this->t['member']);
        pushSubscribe($this, $this->t['member2']);
        pushSubscribe($this, $this->t['admin']);
        DB::table('user_out_of_office')->insert(['sub' => $this->t['member'], 'starts_on' => '2026-11-25', 'ends_on' => '2026-11-27', 'inbox_only' => false, 'pause_digest' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(Api::user($this->t['admin']));
        $this->putJson('/api/v1/me/notification-settings', ['events' => ['assigned' => ['push' => false]]])->assertOk();
        ($this->assign)($this->t['member']);
        ($this->assign)($this->t['admin']);
        ($this->assign)($this->t['member2']);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['visibility' => 'private']));

        expect(runPushes($this, '2026-11-26 10:00:00 UTC'))->toBe(0)
            ->and($this->push->sent)->toBe([])
            ->and(DB::connection('pgsql_owner')->table('notification_deliveries')->where('channel', 'push')->where('status', 'pending')->count())->toBe(0)
            // switched off: no push delivery at all for the admin
            ->and(DB::connection('pgsql_owner')->table('notification_deliveries')->where('channel', 'push')->where('sub', $this->t['admin'])->count())->toBe(0);
    });

    it('creates no push for someone without a browser that takes one', function () {
        ($this->assign)($this->t['member']);
        expect(DB::connection('pgsql_owner')->table('notification_deliveries')->where('channel', 'push')->count())->toBe(0);
    });

    it('forgets a browser the push service says is gone', function () {
        $id = pushSubscribe($this, $this->t['member']);
        $this->push->outcomes[$id] = PushOutcome::Gone;
        ($this->assign)($this->t['member']);
        runPushes($this, '2026-11-26 10:00:00 UTC');
        expect(DB::table('push_subscriptions')->where('id', $id)->exists())->toBeFalse();
    });

    it('pushes a reminder at once (ReminderFired, M6.2 T8)', function () {
        pushSubscribe($this, $this->t['member']);
        $this->actingAs(Api::user($this->t['owner']));
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
        $reminder = (string) Str::ulid();
        Api::inScope($this->ws, $this->t['owner'], function () use ($reminder) {
            DB::table('notifications')->insert(['id' => $id = (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'sub' => $this->t['member'], 'kind' => 'reminder', 'task_id' => $this->task['id'],
                'data' => json_encode(['title' => 'Secret hero copy']), 'dedupe_key' => "test:{$reminder}", 'created_at' => now()]);
            DB::table('notification_deliveries')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'notification_id' => $id, 'sub' => $this->t['member'], 'channel' => 'push',
                'dedupe_key' => "test:{$reminder}:push", 'available_at' => now(), 'created_at' => now()]);
        });
        // The listener runs the person's pushes at once (owner connection); here the same run inside the test's transaction.
        expect(Event::hasListeners(ReminderFired::class))->toBeTrue();
        Api::inScope($this->ws, $this->t['owner'], fn () => app(SendPushes::class)->run(DB::connection(), now()->toDateTimeImmutable(), $this->t['member']));

        expect($this->push->sent)->toHaveCount(1)
            ->and(pushLines($this, $this->t['member'])[0]['title'])->toBe('Reminder in Launch');
    });

    it('sends a test to this browser on request, and lets no one read another\'s lines', function () {
        pushSubscribe($this, $this->t['member']);
        $this->withHeaders(Api::key())->postJson('/api/v1/me/push/test', ['endpoint' => pushEndpoint()])->assertStatus(202)->assertJsonPath('data.sent', true);
        expect(pushLines($this, $this->t['member'])[0]['tag'])->toBe('vt-test');

        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson('/api/v1/me/push/lines', ['X-Push-Device' => hash('sha256', pushEndpoint())])->assertNotFound();
        $this->getJson('/api/v1/me/push/lines')->assertNotFound();
        $this->withHeaders(Api::key())->postJson('/api/v1/me/push/test', ['endpoint' => pushEndpoint()])->assertNotFound();
    });
});
