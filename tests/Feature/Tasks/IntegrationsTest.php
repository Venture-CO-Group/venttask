<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Localization\Application\Queries\Messages;
use App\Modules\Platform\Infrastructure\Logging\RedactSecretPaths;
use App\Modules\Tasks\Application\Queries\PersonalIntegrations;
use App\Modules\Tasks\Domain\Ics;
use App\Modules\Tasks\Infrastructure\VentMailWebhookSignature;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.8 part A — I1 calendar feed (ICS) and I2 e-mail to task (spec 23.8; Figma 136:17085 + dev notes
 * 1–2). A personal secret URL / address (hash + sealed copy, regenerate and turn off with Undo); the
 * feed has only my assigned tasks I can see now (rule 2, every workspace of mine — none of anyone
 * else's), dates as RFC 5545 wants them in three time zones; the inbound webhook is HMAC-signed,
 * replay-proof and idempotent, takes mail only from my verified and authenticated address, and never
 * says what it did with a message. Unknown, revoked and malformed tokens look the same.
 */
const INB_SECRET = 'whsec_test_inbound_secret_value';

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->me = $this->t['member'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
    $this->secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret merger', 'visibility' => 'private'], Api::key())->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->secret['id'], $this->me, 'editor');
    RateLimiter::clear('ics:feed');
});

/** @param  array<string, mixed>  $fields */
function igTask(object $test, string $title, array $fields = [], ?string $as = null): string
{
    $test->actingAs(Api::user($as ?? $test->t['owner']));

    return (string) $test->postJson(Api::url($test->ws, 'tasks'), ['title' => $title, 'project_id' => $test->project['id'], 'assignee_sub' => $test->me, ...$fields], Api::key())->assertCreated()->json('data.id');
}

function igFeed(object $test, ?string $sub = null): array
{
    $test->actingAs(Api::user($sub ?? $test->me));

    return $test->postJson(Api::url($test->ws, 'me/integrations/calendar'), [], Api::key())->assertSuccessful()->json();
}

function igToken(string $url): string
{
    return (string) preg_replace('#^.*/ics/u/([A-Za-z0-9_-]+)\.ics$#', '$1', $url);
}

/** The calendar's content lines, unfolded (RFC 5545 3.1). */
function igLines(string $ics): array
{
    return explode("\r\n", rtrim(str_replace("\r\n ", '', $ics), "\r\n"));
}

/** @return list<array<string, string>> property line → value, per VEVENT */
function igEvents(string $ics): array
{
    $events = [];
    $current = null;
    foreach (igLines($ics) as $line) {
        if ($line === 'BEGIN:VEVENT') {
            $current = [];
        } elseif ($line === 'END:VEVENT') {
            $events[] = $current;
            $current = null;
        } elseif ($current !== null) {
            [$name, $value] = explode(':', $line, 2);
            $current[$name] = $value;
        }
    }

    return $events;
}

function igEventFor(string $ics, string $taskId): ?array
{
    foreach (igEvents($ics) as $event) {
        if ($event['UID'] === "{$taskId}@task.ventureco.app") {
            return $event;
        }
    }

    return null;
}

describe('I1 — calendar feed', function () {
    it('makes a secret feed URL stored only as a hash and a sealed copy, shown again to me only', function () {
        $res = igFeed($this);
        $url = $res['data']['calendar']['url'];
        expect($url)->toMatch('#^https?://[^/]+/ics/u/[A-Za-z0-9_-]{43}\.ics$#')
            ->and($res['undo_token'])->toBeNull()
            ->and($res['data']['calendar']['include_description'])->toBeFalse()
            ->and($res['data']['calendar']['project_ids'])->toBe([]);
        $row = DB::table('calendar_feeds')->where('sub', $this->me)->first();
        expect($row->token_hash)->toBe(hash('sha256', igToken($url)))
            ->and(json_encode($row))->not->toContain(igToken($url));
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.calendar.url', $url);
        // Someone else's view never has my feed.
        $this->actingAs(Api::user($this->t['member2']));
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertOk()->assertJsonPath('data.calendar', null);
    });

    it('says how many tasks the feed carries and when a calendar last fetched it (M6.10, Figma 161:26408)', function () {
        igTask($this, 'Ship the beta', ['due_on' => '2026-12-05']);
        igTask($this, 'No date');
        $res = igFeed($this);
        expect($res['data']['calendar']['tasks'])->toBe(1)
            ->and($res['data']['calendar']['last_fetched_at'])->toBeNull();
        $this->get('/ics/u/'.igToken($res['data']['calendar']['url']).'.ics')->assertOk();
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertOk()
            ->assertJsonPath('data.calendar.tasks', 1)
            ->assertJson(fn ($json) => $json->whereType('data.calendar.last_fetched_at', 'string')->etc());
    });

    it('lists only open, dated tasks assigned to me that I can see now — with the headers that keep the token in', function () {
        $mine = igTask($this, 'Ship the beta', ['due_on' => '2026-12-05']);
        $private = igTask($this, 'Merger memo', ['due_on' => '2026-12-06', 'project_id' => $this->secret['id']]);
        $lost = igTask($this, 'Lost project task', ['due_on' => '2026-12-07', 'project_id' => $this->secret['id']]);
        igTask($this, 'Someone else', ['due_on' => '2026-12-05', 'assignee_sub' => $this->t['member2']]);
        igTask($this, 'No date');
        $done = igTask($this, 'Already done', ['due_on' => '2026-12-05']);
        $this->patchJson(Api::url($this->ws, "tasks/{$done}"), ['completed' => true], Api::ifMatch(1))->assertOk();
        // My own private task (no project) is mine too.
        $own = igTask($this, 'My errand', ['due_on' => '2026-12-08', 'project_id' => null], $this->me);

        $url = igFeed($this)['data']['calendar']['url'];
        $res = $this->get('/ics/u/'.igToken($url).'.ics')->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Content-Disposition', 'attachment; filename="venttask.ics"');
        $ics = $res->getContent();
        $uids = array_column(igEvents($ics), 'UID');
        expect($uids)->toEqualCanonicalizing(["{$mine}@task.ventureco.app", "{$private}@task.ventureco.app", "{$lost}@task.ventureco.app", "{$own}@task.ventureco.app"])
            ->and(igLines($ics)[0])->toBe('BEGIN:VCALENDAR')
            ->and($ics)->toContain("VERSION:2.0\r\n")->toContain("PRODID:-//Venture Co//ventTask//EN\r\n")->toEndWith("END:VCALENDAR\r\n")
            ->and(igEventFor($ics, $mine)['DESCRIPTION'])->toBe('Website relaunch\n'.rtrim((string) config('app.url'), '/').'/w/'.$this->ws['slug'].'?task='.$mine)
            ->and(igEventFor($ics, $private)['CATEGORIES'])->toBe('Secret merger')
            ->and(igEventFor($ics, $own))->not->toHaveKey('CATEGORIES');

        // Taken off the private project (rule 2): its tasks leave my feed, though still assigned to me.
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->secret['id'])->where('sub', $this->me)->delete());
        $after = array_column(igEvents($this->get('/ics/u/'.igToken($url).'.ics')->getContent()), 'UID');
        expect($after)->toEqualCanonicalizing(["{$mine}@task.ventureco.app", "{$own}@task.ventureco.app"]);
    });

    it('never shows another workspace — only mine, and none after I leave', function () {
        $other = Tenancy::workspace('Bravo', [$this->t['member2'] => 'owner', $this->me => 'member']);
        $this->actingAs(Api::user($this->t['member2']));
        $bravo = $this->postJson(Api::url($other, 'projects'), ['name' => 'Bravo board'], Api::key())->json('data');
        $there = $this->postJson(Api::url($other, 'tasks'), ['title' => 'Bravo task', 'project_id' => $bravo['id'], 'assignee_sub' => $this->me, 'due_on' => '2026-12-09'], Api::key())->assertCreated()->json('data.id');
        $third = Tenancy::workspace('Charlie', [$this->t['member2'] => 'owner']);
        $charlie = $this->postJson(Api::url($third, 'projects'), ['name' => 'Charlie board'], Api::key())->json('data');
        $this->postJson(Api::url($third, 'tasks'), ['title' => 'Charlie task', 'project_id' => $charlie['id'], 'due_on' => '2026-12-09'], Api::key())->assertCreated();

        $url = igFeed($this)['data']['calendar']['url'];
        $ics = $this->get('/ics/u/'.igToken($url).'.ics')->getContent();
        expect(igEventFor($ics, $there)['SUMMARY'])->toBe('Bravo task')->and($ics)->not->toContain('Charlie');

        Api::inScope($other, $this->t['member2'], fn () => DB::table('workspace_members')->where('workspace_id', $other['id'])->where('sub', $this->me)->delete());
        expect($this->get('/ics/u/'.igToken($url).'.ics')->getContent())->not->toContain('Bravo');
    });

    it('writes all-day dates as DATE, a range as DTSTART / DTEND, a deadline in UTC', function (string $zone, string $rangeStart) {
        DB::table('user_profiles')->where('sub', $this->me)->update(['timezone' => $zone]);
        $allDay = igTask($this, 'All day', ['due_on' => '2026-12-05']);
        $range = igTask($this, 'Range', ['start_on' => '2026-12-03', 'due_on' => '2026-12-05']);
        $timed = igTask($this, 'Timed', ['due_at' => '2026-12-05T14:30:00Z']);
        $timedRange = igTask($this, 'Timed range', ['start_on' => '2026-12-03', 'due_at' => '2026-12-05T14:30:00Z']);
        $ics = $this->get('/ics/u/'.igToken(igFeed($this)['data']['calendar']['url']).'.ics')->getContent();

        expect(igEventFor($ics, $allDay))->toMatchArray(['DTSTART;VALUE=DATE' => '20261205', 'DTEND;VALUE=DATE' => '20261206'])
            ->and(igEventFor($ics, $range))->toMatchArray(['DTSTART;VALUE=DATE' => '20261203', 'DTEND;VALUE=DATE' => '20261206'])
            ->and(igEventFor($ics, $timed))->toMatchArray(['DTSTART' => '20261205T143000Z'])
            ->and(igEventFor($ics, $timed))->not->toHaveKey('DTEND')
            // The start day begins at midnight where I am.
            ->and(igEventFor($ics, $timedRange))->toMatchArray(['DTSTART' => $rangeStart, 'DTEND' => '20261205T143000Z']);
    })->with([
        'Budapest' => ['Europe/Budapest', '20261202T230000Z'],
        'UTC' => ['UTC', '20261203T000000Z'],
        'Mexico City' => ['America/Mexico_City', '20261203T060000Z'],
    ]);

    it('escapes TEXT and folds lines at 75 octets without splitting a character', function () {
        $title = 'Árvíztűrő tükörfúrógép; review, sign\\off — '.str_repeat('ő', 40);
        $id = igTask($this, $title, ['due_on' => '2026-12-05']);
        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(Api::url($this->ws, "tasks/{$id}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Line one']]], ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '<script>x</script>']]]]]], Api::ifMatchDescription(1, 1))->assertOk();
        $url = igFeed($this)['data']['calendar']['url'];
        $this->patchJson(Api::url($this->ws, 'me/integrations/calendar'), ['include_description' => true])->assertOk();
        $ics = $this->get('/ics/u/'.igToken($url).'.ics')->getContent();

        foreach (explode("\r\n", $ics) as $raw) {
            expect(strlen($raw))->toBeLessThanOrEqual(75)->and(mb_check_encoding($raw, 'UTF-8'))->toBeTrue();
        }
        $event = igEventFor($ics, $id);
        expect($event['SUMMARY'])->toBe(Ics::escape($title))
            ->and($event['SUMMARY'])->toContain('\;')->toContain('\,')->toContain('\\\\')
            ->and($event['DESCRIPTION'])->toContain('Line one')->toContain('<script>x</script>') // plain text, as written
            ->and(Ics::escape("a\r\nb\x07"))->toBe('a\nb');
    });

    it('leaves descriptions out by default and narrows to the chosen projects', function () {
        $a = igTask($this, 'In website', ['due_on' => '2026-12-05']);
        $b = igTask($this, 'In secret', ['due_on' => '2026-12-05', 'project_id' => $this->secret['id']]);
        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(Api::url($this->ws, "tasks/{$a}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Confidential notes']]]]]], Api::ifMatchDescription(1, 1))->assertOk();
        $url = igFeed($this)['data']['calendar']['url'];
        expect($this->get('/ics/u/'.igToken($url).'.ics')->getContent())->not->toContain('Confidential');

        $this->patchJson(Api::url($this->ws, 'me/integrations/calendar'), ['project_ids' => [$this->secret['id']]])->assertOk()
            ->assertJsonPath('data.calendar.project_ids', [$this->secret['id']]);
        $uids = array_column(igEvents($this->get('/ics/u/'.igToken($url).'.ics')->getContent()), 'UID');
        expect($uids)->toBe(["{$b}@task.ventureco.app"]);
    });

    it('refuses a project I cannot see, or another workspace\'s, as not found', function () {
        igFeed($this, $this->t['member2']);
        // member2 is not on the private project.
        $this->patchJson(Api::url($this->ws, 'me/integrations/calendar'), ['project_ids' => [$this->secret['id']]])->assertNotFound();
        $other = Tenancy::workspace('Delta', [$this->t['owner'] => 'owner']);
        $this->actingAs(Api::user($this->t['owner']));
        $delta = $this->postJson(Api::url($other, 'projects'), ['name' => 'Delta'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, 'me/integrations/calendar'), ['project_ids' => [$delta['id']]])->assertNotFound();
        $this->patchJson(Api::url($this->ws, 'me/integrations/calendar'), ['project_ids' => ['nope']])->assertUnprocessable();
    });

    it('answers unknown, malformed, revoked, regenerated and erased tokens with one identical 404', function () {
        $first = igToken(igFeed($this)['data']['calendar']['url']);
        $second = igToken(igFeed($this)['data']['calendar']['url']);
        expect($second)->not->toBe($first);
        $samples = [
            $this->get('/ics/u/'.str_repeat('A', 43).'.ics'),
            $this->get('/ics/u/short.ics'),
            $this->get("/ics/u/{$first}.ics"), // regenerated: gone at once
        ];
        $this->deleteJson(Api::url($this->ws, 'me/integrations/calendar'))->assertOk();
        $samples[] = $this->get("/ics/u/{$second}.ics"); // turned off
        $third = igToken(igFeed($this)['data']['calendar']['url']);
        DB::table('user_profiles')->where('sub', $this->me)->update(['erased_at' => now()]);
        $samples[] = $this->get("/ics/u/{$third}.ics");

        $shape = fn (TestResponse $r): array => [$r->getStatusCode(), $r->getContent(), $r->headers->get('Content-Type'), $r->headers->get('Cache-Control'), $r->headers->get('Referrer-Policy'), $r->headers->has('ETag')];
        foreach ($samples as $sample) {
            expect($shape($sample))->toBe([404, "Not found\n", 'text/plain; charset=utf-8', 'no-store, private', 'no-referrer', false]);
        }
    });

    it('regenerates with an Undo that brings the old URL back and stops the new one', function () {
        $old = igToken(igFeed($this)['data']['calendar']['url']);
        $this->patchJson(Api::url($this->ws, 'me/integrations/calendar'), ['include_description' => true])->assertOk();
        $res = igFeed($this);
        $new = igToken($res['data']['calendar']['url']);
        expect($res['undo_token'])->toBeString()->and($res['data']['calendar']['include_description'])->toBeTrue();
        $this->get("/ics/u/{$old}.ics")->assertNotFound();
        $this->get("/ics/u/{$new}.ics")->assertOk();

        $this->postJson('/api/v1/undo/'.$res['undo_token'])->assertSuccessful();
        $this->get("/ics/u/{$old}.ics")->assertOk();
        $this->get("/ics/u/{$new}.ics")->assertNotFound();
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertJsonPath('data.calendar.url', PersonalIntegrations::feedUrl($old));
    });

    it('turns the feed off with an Undo; nothing to turn off is 404; someone else cannot redeem my Undo', function () {
        $token = igToken(igFeed($this)['data']['calendar']['url']);
        $undo = $this->deleteJson(Api::url($this->ws, 'me/integrations/calendar'))->assertOk()->assertJsonPath('data.calendar', null)->json('undo_token');
        $this->get("/ics/u/{$token}.ics")->assertNotFound();
        $this->deleteJson(Api::url($this->ws, 'me/integrations/calendar'))->assertNotFound();
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson('/api/v1/undo/'.$undo)->assertNotFound();
        $this->actingAs(Api::user($this->me));
        $this->postJson('/api/v1/undo/'.$undo)->assertSuccessful();
        $this->get("/ics/u/{$token}.ics")->assertOk();
    });

    it('answers 304 to the ETag it gave while nothing changed', function () {
        igTask($this, 'Ship', ['due_on' => '2026-12-05']);
        $token = igToken(igFeed($this)['data']['calendar']['url']);
        $etag = (string) $this->get("/ics/u/{$token}.ics")->assertOk()->headers->get('ETag');
        $this->get("/ics/u/{$token}.ics", ['If-None-Match' => $etag])->assertStatus(304)->assertHeader('Cache-Control', 'no-store, private');
        igTask($this, 'Another', ['due_on' => '2026-12-06']);
        $this->get("/ics/u/{$token}.ics", ['If-None-Match' => $etag])->assertOk();
    });

    it('limits a feed per hour and an address per minute, whatever token it tries', function () {
        config(['venttask.integrations.ics_per_feed_hour' => 2]);
        $token = igToken(igFeed($this)['data']['calendar']['url']);
        $this->get("/ics/u/{$token}.ics")->assertOk();
        $this->get("/ics/u/{$token}.ics")->assertOk();
        $this->get("/ics/u/{$token}.ics")->assertStatus(429);
        RateLimiter::clear('ics:feed:'.DB::table('calendar_feeds')->where('sub', $this->me)->value('id'));

        $last = null;
        for ($i = 0; $i < 61; $i++) {
            $last = $this->get('/ics/u/'.Str::random(43).'.ics');
        }
        expect($last->getStatusCode())->toBe(429);
    });

    it('never writes the token to the log', function () {
        $token = igToken(igFeed($this)['data']['calendar']['url']);
        $logged = [];
        Log::listen(function ($event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->get("/ics/u/{$token}.ics")->assertOk();
        $this->get('/ics/u/'.strrev($token).'.ics')->assertNotFound();
        expect(implode("\n", $logged))->not->toContain($token)->not->toContain(strrev($token))
            // The net under it: a path with a token in a log line is redacted.
            ->and(RedactSecretPaths::redact("GET /ics/u/{$token}.ics failed"))->toBe('GET /ics/u/[redacted].ics failed');
    });
});

/** A signed ventMail delivery. */
function igDeliver(object $test, array $payload, ?int $time = null, ?string $secret = null): TestResponse
{
    $raw = json_encode($payload, JSON_THROW_ON_ERROR);

    return $test->call('POST', '/hooks/ventmail/inbound', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_VENTMAIL_SIGNATURE' => VentMailWebhookSignature::header($raw, $secret ?? INB_SECRET, $time ?? time()),
    ], $raw);
}

/** @param  array<string, mixed>  $over */
function igMail(object $test, string $to, array $over = []): array
{
    return [
        'format' => 'venttask-inbound/1',
        'id' => (string) Str::ulid(),
        'message_id' => '<'.Str::random(12).'@mail.example.test>',
        'received_at' => now()->toIso8601ZuluString(),
        'envelope' => ['mail_from' => "{$test->me}@example.test", 'rcpt_to' => [$to]],
        'from' => ['address' => "{$test->me}@example.test", 'name' => 'Me'],
        'to' => [['address' => $to]],
        'cc' => [],
        'subject' => 'Call the printer',
        'text' => "Hi,\n\nPlease call them <b>today</b>.\r\nThanks",
        'authentication' => ['spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass', 'dkim_aligned' => true],
        'attachments' => [],
        ...$over,
    ];
}

function igAddress(object $test, ?string $sub = null): string
{
    $test->actingAs(Api::user($sub ?? $test->me));

    return (string) $test->postJson(Api::url($test->ws, 'me/integrations/email'), [], Api::key())->assertSuccessful()->json('data.email.address');
}

/** @return list<object> tasks with this title in the team's workspace (read in its scope: RLS) */
function igMade(string $title): array
{
    $test = test();

    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('tasks')->where('title', $title)->get()->all());
}

/** Reads the team workspace's rows in its scope. */
function igIn(Closure $callback): mixed
{
    $test = test();

    return Api::inScope($test->ws, $test->t['owner'], $callback);
}

describe('I2 — e-mail to task switched off (owner, 2026-11-30: backlog M7)', function () {
    beforeEach(function () {
        // Everything else is ready (live driver, secret): the feature flag alone keeps it closed.
        config(['venttask.features.mail_in' => false, 'venttask.drivers.inbound_mail' => 'ventmail', 'venttask.ventmail.inbound_secret' => INB_SECRET]);
    });

    it('is off by default', function () {
        expect((require base_path('config/venttask.php'))['features']['mail_in'])->toBeFalse();
    })->skip(fn () => getenv('VENTTASK_MAIL_IN') !== false, 'VENTTASK_MAIL_IN set in this environment');

    it('answers the inbound webhook 404 before reading anything — even a validly signed delivery', function () {
        igDeliver($this, igMail($this, str_repeat('a', 32).'@in.task.ventureco.app'))->assertNotFound();
        $this->call('POST', '/hooks/ventmail/inbound', [], [], [], ['CONTENT_TYPE' => 'application/json'], 'not json')->assertNotFound();
    });

    it('has no personal e-mail address API: create, regenerate, target and turn off are 404, and none is made', function () {
        $this->actingAs(Api::user($this->me));
        $this->postJson(Api::url($this->ws, 'me/integrations/email'), [], Api::key())->assertNotFound();
        $this->patchJson(Api::url($this->ws, 'me/integrations/email'), ['workspace_id' => $this->ws['id'], 'project_id' => null])->assertNotFound();
        $this->deleteJson(Api::url($this->ws, 'me/integrations/email'))->assertNotFound();
        expect(DB::table('inbound_addresses')->count())->toBe(0);
        // The calendar feed is not affected.
        $this->postJson(Api::url($this->ws, 'me/integrations/calendar'), [], Api::key())->assertCreated();
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertOk()
            ->assertJsonPath('data.email_enabled', false)->assertJsonPath('data.email', null);
        $this->getJson(Api::url($this->ws, 'workspace-integrations'))->assertOk()->assertJsonPath('data.email.enabled', false);
    });

    it('hides an address made while the flag was on, and keeps it for when it comes back', function () {
        config(['venttask.features.mail_in' => true]);
        igAddress($this);
        config(['venttask.features.mail_in' => false]);
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertJsonPath('data.email', null);
        expect(DB::table('inbound_addresses')->whereNull('revoked_at')->count())->toBe(1);
    });
});

describe('I2 — e-mail to task', function () {
    beforeEach(function () {
        config(['venttask.features.mail_in' => true, 'venttask.drivers.inbound_mail' => 'ventmail', 'venttask.ventmail.inbound_secret' => INB_SECRET]);
    });

    it('gives a personal address in the inbound domain, "not live" while ventMail is Null, and no webhook then', function () {
        config(['venttask.drivers.inbound_mail' => 'null']);
        $address = igAddress($this);
        expect($address)->toMatch('/^[a-z2-7]{32}@in\.task\.ventureco\.app$/');
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertJsonPath('data.email_live', false)
            ->assertJsonPath('data.email.workspace_id', $this->ws['id'])->assertJsonPath('data.email.project_id', null);
        igDeliver($this, igMail($this, $address))->assertNotFound();
        expect(igMade('Call the printer'))->toBe([]);
        config(['venttask.drivers.inbound_mail' => 'ventmail', 'venttask.ventmail.inbound_secret' => '']);
        igDeliver($this, igMail($this, $address))->assertNotFound();
    });

    it('turns a verified, authenticated e-mail into my private task: subject, plain-text body, files to scan, cc followers who can see it', function () {
        $address = igAddress($this);
        $this->getJson(Api::url($this->ws, 'me/integrations'))->assertJsonPath('data.email_live', true);
        $mail = igMail($this, $address, [
            'cc' => [['address' => "{$this->t['member2']}@example.test"], ['address' => 'stranger@example.test']],
            'attachments' => [['filename' => '../../etc/brief.pdf', 'content_type' => 'application/pdf', 'size' => 9, 'content_base64' => base64_encode('%PDF-1.4 x')]],
        ]);
        igDeliver($this, $mail)->assertStatus(202)->assertContent('{}');

        $task = igMade('Call the printer')[0];
        expect(trim((string) $task->workspace_id))->toBe($this->ws['id'])
            ->and($task->created_by)->toBe($this->me)->and($task->assignee_sub)->toBe($this->me)
            ->and($task->description_text)->toContain('Please call them <b>today</b>.')
            ->and(igIn(fn () => DB::table('project_tasks')->where('task_id', $task->id)->count()))->toBe(0);
        $doc = json_decode((string) $task->description, true);
        expect($doc['content'][1]['content'])->toEqual([['type' => 'text', 'text' => 'Please call them <b>today</b>.'], ['type' => 'hardBreak'], ['type' => 'text', 'text' => 'Thanks']]);
        $file = igIn(fn () => DB::table('files')->where('task_id', $task->id)->first());
        expect($file->name)->toBe('brief.pdf')->and($file->origin)->toBe('email')->and($file->scan_status)->not->toBe('clean'); // Null scanner: unscanned — closed (rule 9)
        $this->actingAs(Api::user($this->me));
        $this->getJson(Api::url($this->ws, "files/{$file->id}/download"))->assertStatus(409);
        // A private task: a cc'd member cannot see it, so does not follow it (rule 2).
        expect(igIn(fn () => DB::table('task_followers')->where('task_id', $task->id)->pluck('sub')->all()))->not->toContain($this->t['member2']);
    });

    it('puts it into the chosen project, where a cc\'d member who sees it follows — never an outsider', function () {
        $address = igAddress($this);
        $this->patchJson(Api::url($this->ws, 'me/integrations/email'), ['workspace_id' => $this->ws['id'], 'project_id' => $this->project['id']])->assertOk()
            ->assertJsonPath('data.email.project_id', $this->project['id']);
        $outsider = Tenancy::sub();
        Tenancy::profile($outsider);
        igDeliver($this, igMail($this, $address, ['cc' => [['address' => strtoupper("{$this->t['member2']}@example.test")], ['address' => "{$outsider}@example.test"]]]))->assertStatus(202);
        $task = igMade('Call the printer')[0];
        expect(trim((string) igIn(fn () => DB::table('project_tasks')->where('task_id', $task->id)->value('project_id'))))->toBe($this->project['id'])
            ->and(igIn(fn () => DB::table('task_followers')->where('task_id', $task->id)->pluck('sub')->all()))->toContain($this->t['member2'])->not->toContain($outsider);
    });

    it('refuses a target workspace I am not in (404) and a project I only view (403)', function () {
        igAddress($this);
        $other = Tenancy::workspace('Echo', [$this->t['owner'] => 'owner']);
        $this->patchJson(Api::url($this->ws, 'me/integrations/email'), ['workspace_id' => $other['id'], 'project_id' => null])->assertNotFound();
        $this->actingAs(Api::user($this->t['owner']));
        $viewOnly = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Read only', 'visibility' => 'private'], Api::key())->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $viewOnly['id'], $this->me, 'viewer');
        $this->actingAs(Api::user($this->me));
        $this->patchJson(Api::url($this->ws, 'me/integrations/email'), ['workspace_id' => $this->ws['id'], 'project_id' => $viewOnly['id']])->assertForbidden();
        $this->patchJson(Api::url($this->ws, 'me/integrations/email'), ['workspace_id' => $this->ws['id'], 'project_id' => $this->secret['id']])->assertOk();
    });

    it('drops — with the same answer — unknown and revoked addresses, other senders and spoofed ones', function () {
        $address = igAddress($this);
        $answers = [
            igDeliver($this, igMail($this, str_repeat('a', 32).'@in.task.ventureco.app', ['subject' => 'Unknown'])),
            igDeliver($this, igMail($this, 'not-a-token@in.task.ventureco.app', ['subject' => 'Malformed'])),
            igDeliver($this, igMail($this, $address, ['subject' => 'Other sender', 'from' => ['address' => "{$this->t['member2']}@example.test"]])),
            igDeliver($this, igMail($this, $address, ['subject' => 'Spoofed', 'authentication' => ['spf' => 'pass', 'dkim' => 'fail', 'dmarc' => 'fail', 'dkim_aligned' => false]])),
            igDeliver($this, igMail($this, $address, ['subject' => 'SPF only', 'authentication' => ['spf' => 'pass', 'dkim' => 'none', 'dmarc' => 'none', 'dkim_aligned' => false]])),
            igDeliver($this, igMail($this, $address, ['subject' => 'No auth', 'authentication' => null])),
        ];
        $this->deleteJson(Api::url($this->ws, 'me/integrations/email'))->assertOk();
        $answers[] = igDeliver($this, igMail($this, $address, ['subject' => 'Revoked']));
        foreach ($answers as $answer) {
            expect([$answer->getStatusCode(), $answer->getContent()])->toBe([202, '{}']);
        }
        foreach (['Unknown', 'Malformed', 'Other sender', 'Spoofed', 'SPF only', 'No auth', 'Revoked'] as $subject) {
            expect(igMade($subject))->toBe([]);
        }
        // DKIM aligned with no DMARC policy is enough.
        $fresh = igAddress($this);
        igDeliver($this, igMail($this, $fresh, ['subject' => 'Aligned DKIM', 'authentication' => ['spf' => 'none', 'dkim' => 'pass', 'dmarc' => 'none', 'dkim_aligned' => true]]))->assertStatus(202);
        expect(igMade('Aligned DKIM'))->toHaveCount(1);
    });

    it('checks the signature over the raw body and its age; a replay or a second delivery of the same message makes one task', function () {
        $address = igAddress($this);
        $mail = igMail($this, $address);
        igDeliver($this, $mail, secret: 'whsec_wrong')->assertStatus(401);
        igDeliver($this, $mail, time: time() - 301)->assertStatus(401);
        // Clearly outside the window: at +301 a request handled a second later sits exactly on the 300 s edge.
        igDeliver($this, $mail, time: time() + 360)->assertStatus(401);
        $this->call('POST', '/hooks/ventmail/inbound', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($mail))->assertStatus(401);
        // The body changed after signing.
        $raw = json_encode($mail);
        $this->call('POST', '/hooks/ventmail/inbound', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_VENTMAIL_SIGNATURE' => VentMailWebhookSignature::header($raw, INB_SECRET, time())], str_replace('Call the printer', 'Call the hacker', $raw))->assertStatus(401);
        expect(igMade('Call the printer'))->toBe([]);

        igDeliver($this, $mail)->assertStatus(202);
        igDeliver($this, $mail)->assertStatus(202); // replay inside the window
        igDeliver($this, [...$mail, 'id' => (string) Str::ulid()])->assertStatus(202); // ventMail retried the same Message-ID
        expect(igMade('Call the printer'))->toHaveCount(1);
    });

    it('refuses malformed, oversized and over-attached deliveries before any lookup', function () {
        $address = igAddress($this);
        igDeliver($this, [...igMail($this, $address), 'format' => 'other/1'])->assertStatus(422);
        igDeliver($this, [...igMail($this, $address), 'id' => 'nope'])->assertStatus(422);
        config(['venttask.integrations.inbound_max_attachments' => 2, 'venttask.integrations.inbound_attachment_max_mb' => 1]);
        $one = ['filename' => 'a.txt', 'content_type' => 'text/plain', 'size' => 1, 'content_base64' => base64_encode('a')];
        igDeliver($this, igMail($this, $address, ['attachments' => [$one, $one, $one]]))->assertStatus(422)->assertJsonPath('code', 'payload_invalid');
        igDeliver($this, igMail($this, $address, ['attachments' => [[...$one, 'content_base64' => base64_encode(str_repeat('x', 1024 * 1024 + 1))]]]))->assertStatus(422);
        igDeliver($this, igMail($this, $address, ['attachments' => [[...$one, 'content_base64' => '!!not base64!!']]]))->assertStatus(422);
        config(['venttask.integrations.inbound_max_body_mb' => 1]);
        igDeliver($this, igMail($this, $address, ['text' => str_repeat('y', 1024 * 1024)]))->assertStatus(413);
        expect(igMade('Call the printer'))->toBe([]);
    });

    it('takes at most so many e-mails an hour from one address', function () {
        config(['venttask.integrations.inbound_per_address_hour' => 2]);
        $address = igAddress($this);
        foreach (['One', 'Two', 'Three'] as $subject) {
            igDeliver($this, igMail($this, $address, ['subject' => $subject]))->assertStatus(202);
        }
        RateLimiter::clear('inbound:address:'.DB::table('inbound_addresses')->where('sub', $this->me)->value('id'));
        expect(igMade('One'))->toHaveCount(1)->and(igMade('Two'))->toHaveCount(1)->and(igMade('Three'))->toBe([]);
    });

    it('gives an empty subject a title in my language and keeps going after I left the target workspace', function () {
        DB::table('user_profiles')->where('sub', $this->me)->update(['locale' => 'hu']);
        $address = igAddress($this);
        $other = Tenancy::workspace('Foxtrot', [$this->t['owner'] => 'owner', $this->me => 'member']);
        $this->patchJson(Api::url($this->ws, 'me/integrations/email'), ['workspace_id' => $other['id'], 'project_id' => null])->assertOk();
        Api::inScope($other, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $other['id'])->where('sub', $this->me)->delete());
        igDeliver($this, igMail($this, $address, ['subject' => "  \n "]))->assertStatus(202);
        $title = app(Messages::class)->text('hu', 'notify.inbound.no_subject');
        $task = igMade($title)[0];
        expect(trim((string) $task->workspace_id))->toBe($this->ws['id']); // back to my first workspace
    });
});

describe('personal data — I1 / I2', function () {
    it('exports my feeds and addresses without any secret, (the erasure: AccountErasureTest)', function () {
        config(['venttask.features.mail_in' => true]);
        $url = igFeed($this)['data']['calendar']['url'];
        $address = igAddress($this);
        $export = $this->get('/me/export')->assertOk()->json();
        expect($export['integrations']['calendar_feeds'])->toHaveCount(1)
            ->and($export['integrations']['email_to_task_addresses'])->toHaveCount(1)
            ->and(json_encode($export['integrations']))->not->toContain(igToken($url))->not->toContain(explode('@', $address)[0])->not->toContain('token');

    });
});
