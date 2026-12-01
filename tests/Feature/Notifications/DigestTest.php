<?php

declare(strict_types=1);

use App\Modules\Notifications\Application\Actions\SendDigests;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.7 I4 (spec 23.7, Figma 136:16693 dev note 3, 146:25502 dev note 3): the summary e-mail through
 * ventMail — daily (on the work days) or weekly (the first work day), at the person's hour in their
 * own time zone; overdue, due, newly assigned, mentions and status updates of followed projects;
 * skipped while away; nothing when empty; the first template's variables are all still sent.
 */
final class DigestMailer implements Mailer
{
    /** @var list<array{template: string, to: string, locale: string, variables: array<string, mixed>, key: string}> */
    public array $sent = [];

    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
    {
        $this->sent[] = ['template' => $template, 'to' => $to, 'locale' => $locale, 'variables' => $variables, 'key' => $idempotencyKey];
    }
}

/** @return list<array<string, mixed>> the summaries the member got */
function memberDigests(object $test): array
{
    return collect($test->mail->sent)->where('to', $test->t['member'].'@example.test')->values()->all();
}

function runDigests(object $test, string $at): int
{
    $test->travelTo(new DateTimeImmutable($at));

    return Api::inScope($test->ws, $test->t['owner'], fn () => app(SendDigests::class)->run(DB::connection(), new DateTimeImmutable($at)));
}

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-27 10:00:00 UTC')); // Friday before
    $this->mail = new DigestMailer;
    $this->app->instance(Mailer::class, $this->mail);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'])->assertCreated()->json('data');
    // One overdue, one due on Wednesday of the week of Monday 2026-11-30.
    foreach ([['Submit report', '2026-11-26'], ['Review hero copy', '2026-12-02']] as [$title, $due]) {
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member'], 'due_on' => $due])->assertCreated();
    }
    app(DrainOutbox::class)->handle(500);
    // The Inbox stamps lines with the database clock: these two belong to last Friday.
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->update(['created_at' => '2026-11-27 10:00:00+00']));
    $this->actingAs(Api::user($this->t['member']));
});

it('sends the weekly summary on the first work day at the person\'s hour, in their time zone', function (string $zone, string $early, string $onTime, string $tuesday) {
    DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
    $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => true, 'time' => '07:00', 'frequency' => 'weekly'], 'workdays' => [1, 2, 3, 4, 5]])->assertOk()
        ->assertJsonPath('data.digest.frequency', 'weekly');

    runDigests($this, $early);
    expect(memberDigests($this))->toBe([]);
    runDigests($this, $onTime);
    runDigests($this, $onTime);
    runDigests($this, $tuesday);
    $mails = memberDigests($this);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]['template'])->toBe('venttask_digest') // until the owner adds the weekly template (H41)
        ->and($mails[0]['key'])->toBe("digest:{$this->t['member']}:2026-11-30");
    $v = $mails[0]['variables'];
    expect($v['subject'])->toBe('Your week · Nov 30 – Dec 6')
        ->and($v['period'])->toBe('weekly')
        ->and($v['template_version'])->toBe('2')
        ->and($v['overdue_heading'])->toBe('Overdue · 1')
        ->and($v['overdue_lines'])->toBe('Submit report · Nov 26')
        ->and($v['due_heading'])->toBe('Due this week · 1')
        ->and($v['due_lines'])->toBe('Review hero copy · Wed')
        ->and($v['schedule'])->toBe('Weekly · Monday 07:00 · change it in Settings → Notifications')
        // the first template's variables are all there
        ->and(array_keys($v))->toContain('subject', 'heading', 'summary', 'tasks', 'more', 'cta_label', 'cta_url', 'settings_label', 'settings_url', 'footer', 'locale')
        ->and($v['tasks'])->toBe("Overdue · 1\nSubmit report · Nov 26\nDue this week · 1\nReview hero copy · Wed");
    expect(DB::table('digest_runs')->where('sub', $this->t['member'])->value('frequency'))->toBe('weekly');
})->with([
    'Budapest' => ['Europe/Budapest', '2026-11-30 05:00:00 UTC', '2026-11-30 06:00:00 UTC', '2026-12-01 06:00:00 UTC'],
    'UTC' => ['UTC', '2026-11-30 06:00:00 UTC', '2026-11-30 07:00:00 UTC', '2026-12-01 07:00:00 UTC'],
    'Mexico City' => ['America/Mexico_City', '2026-11-30 12:00:00 UTC', '2026-11-30 13:00:00 UTC', '2026-12-01 13:00:00 UTC'],
]);

it('sends the daily summary on work days only, with mentions, new assignments and followed status updates', function () {
    DB::table('user_profiles')->where('sub', $this->t['member'])->update(['locale' => 'hu']);
    $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => true, 'time' => '08:00', 'frequency' => 'daily'], 'workdays' => [1, 2, 3, 4, 5]])->assertOk();
    // On Sunday the owner assigns a new task, mentions the member and posts a status update the member follows.
    $this->travelTo(new DateTimeImmutable('2026-11-29 12:00:00 UTC'));
    $this->actingAs(Api::user($this->t['owner']));
    $task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Book the venue', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member']])->assertCreated()->json('data');
    $mention = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['id' => $this->t['member'], 'label' => 'M']], ['type' => 'text', 'text' => ' look']]]]];
    $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "tasks/{$task['id']}/comments"), ['body' => $mention])->assertCreated();
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "projects/{$this->project['id']}/status-updates"), ['status' => 'at_risk', 'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Late']]]]]])->assertCreated();
    app(DrainOutbox::class)->handle(500);

    expect(runDigests($this, '2026-11-29 08:00:00 UTC'))->toBe(0); // Sunday: not a work day
    runDigests($this, '2026-11-30 08:00:00 UTC');
    $mails = memberDigests($this);
    expect($mails)->toHaveCount(1);
    $v = $mails[0]['variables'];
    expect($v['period'])->toBe('daily')
        ->and($v['assigned_heading'])->toBe('Neked kiosztva · 1')
        ->and($v['assigned_lines'])->toBe('Book the venue')
        ->and($v['mentions_lines'])->toBe('Book the venue')
        ->and($v['status_heading'])->toBe('Státuszjelentések · 1')
        ->and($v['status_lines'])->toStartWith('Website relaunch — Veszélyben (')
        ->and($v['overdue_lines'])->toBe('Submit report · nov. 26.')
        ->and($v['due_heading'])->toBeNull();
});

it('uses the weekly template once the owner configures it, and stays silent while away or with nothing to say', function () {
    config(['venttask.digest.weekly_template' => 'venttask_digest_weekly']);
    $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => true, 'time' => '07:00', 'frequency' => 'weekly']])->assertOk();
    runDigests($this, '2026-11-30 07:00:00 UTC');
    expect(memberDigests($this)[0]['template'])->toBe('venttask_digest_weekly');

    // Away the next Monday: nothing.
    DB::table('user_out_of_office')->insert(['sub' => $this->t['member'], 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-08', 'inbox_only' => true, 'pause_digest' => true, 'created_at' => now(), 'updated_at' => now()]);
    runDigests($this, '2026-12-07 07:00:00 UTC');
    // The admin has nothing at all: nothing.
    $this->actingAs(Api::user($this->t['admin']));
    $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => true, 'time' => '07:00', 'frequency' => 'weekly']])->assertOk();
    runDigests($this, '2026-12-14 07:00:00 UTC');
    expect(memberDigests($this))->toHaveCount(2) // the 14th again for the member, not the 7th
        ->and(collect($this->mail->sent)->where('to', $this->t['admin'].'@example.test')->all())->toBe([]);
});

it('keeps the old digest days as work days until the person chooses', function () {
    DB::table('notification_preferences')->insert(['sub' => $this->t['member'], 'settings' => json_encode(['digest' => ['days' => [1, 3]]]), 'updated_at' => now()]);
    $this->getJson('/api/v1/me/notification-settings')->assertOk()->assertJsonPath('data.workdays', [1, 3])
        ->assertJsonPath('data.digest.frequency', 'daily');
    $this->putJson('/api/v1/me/notification-settings', ['workdays' => [5, 1, 1]])->assertOk()->assertJsonPath('data.workdays', [1, 5]);
    $this->putJson('/api/v1/me/notification-settings', ['workdays' => []])->assertUnprocessable();
    $this->putJson('/api/v1/me/notification-settings', ['digest' => ['frequency' => 'hourly']])->assertUnprocessable();
});

describe('M6.10 — Figma 160:26327 (digest column, send time, weekday, test, auto-follow)', function () {
    it('sends at a half hour and on the chosen weekday, and floors a time off the 30-minute grid', function () {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => 'Europe/Budapest']);
        // Any H:i is still taken (/v1, closing review I3) and kept on its half hour.
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['time' => '07:15']])->assertOk()->assertJsonPath('data.digest.time', '07:00');
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['time' => '7:15']])->assertUnprocessable();
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['weekday' => 9]])->assertUnprocessable();
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => true, 'time' => '07:30', 'frequency' => 'weekly', 'weekday' => 3]])->assertOk()
            ->assertJsonPath('data.digest.weekday', 3);

        runDigests($this, '2026-11-30 06:30:00 UTC'); // Monday 07:30 in Budapest: not the chosen day
        runDigests($this, '2026-12-02 06:00:00 UTC'); // Wednesday 07:00 there: too early
        expect(memberDigests($this))->toBe([]);
        runDigests($this, '2026-12-02 06:30:00 UTC'); // Wednesday 07:30 there
        expect(memberDigests($this))->toHaveCount(1)->and(memberDigests($this)[0]['variables']['period'])->toBe('weekly');
    });

    it('carries only the events ticked in the Digest column, other ticked events as "Other updates"', function () {
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => true, 'time' => '08:00', 'frequency' => 'daily'], 'events' => ['due' => ['digest' => false], 'followed' => ['digest' => true]]])->assertOk();
        $this->travelTo(new DateTimeImmutable('2026-11-29 12:00:00 UTC'));
        $this->actingAs(Api::user($this->t['owner']));
        $task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Book the venue', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member']])->assertCreated()->json('data');
        app(DrainOutbox::class)->handle(500);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['completed' => true], Api::ifMatch((int) $task['version']))->assertOk();
        app(DrainOutbox::class)->handle(500);

        runDigests($this, '2026-11-30 08:00:00 UTC');
        $v = memberDigests($this)[0]['variables'];
        expect($v['overdue_heading'])->toBeNull()
            ->and($v['assigned_lines'])->toBe('')
            ->and($v['updates_heading'])->toBe('Other updates · 1')
            ->and($v['updates_lines'])->toContain('completed Book the venue');
    });

    it('mails a preview of my summary on request, to my own address only', function () {
        $this->postJson('/api/v1/me/notification-settings/test-digest', [], Api::key())->assertStatus(202)->assertJsonPath('data.sent', true);
        $mails = memberDigests($this);
        expect($mails)->toHaveCount(1)
            ->and($mails[0]['template'])->toBe('venttask_digest')
            ->and($mails[0]['key'])->toStartWith('digest-preview:')
            ->and($mails[0]['variables']['summary'])->toStartWith('A preview of your summary e-mail')
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('digest_runs')->count()))->toBe(0)
            ->and(collect($this->mail->sent)->where('to', '!=', $this->t['member'].'@example.test')->all())->toBe([]);
    });

    it('tells the one who created a project about its status updates, unless they stopped following their own projects', function () {
        // The admin creates a project and stays out of its members; the owner posts a status update.
        $this->actingAs(Api::user($this->t['admin']));
        $own = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Admin side project'])->assertCreated()->json('data');
        $post = function () use ($own): void {
            $this->actingAs(Api::user($this->t['owner']));
            $this->withHeaders(Api::key())->postJson(Api::url($this->ws, "projects/{$own['id']}/status-updates"), ['status' => 'on_track', 'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Fine']]]]]])->assertCreated();
            app(DrainOutbox::class)->handle(500);
        };
        $count = fn (): int => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('sub', $this->t['admin'])->where('kind', 'status_update')->count());
        $post();
        expect($count())->toBe(1);

        $this->actingAs(Api::user($this->t['admin']));
        $this->putJson('/api/v1/me/notification-settings', ['more' => ['follow_own_projects' => false]])->assertOk();
        $post();
        expect($count())->toBe(1);
    });
});

it('still sends the summary to someone who saved 08:15 before the 30-minute grid (closing review I1)', function () {
    DB::table('notification_preferences')->updateOrInsert(['sub' => $this->t['member']], ['settings' => json_encode(['digest' => ['enabled' => true, 'time' => '08:15', 'frequency' => 'daily']]), 'updated_at' => now()]);
    $this->actingAs(Api::user($this->t['member']));
    $this->getJson('/api/v1/me/notification-settings')->assertOk()->assertJsonPath('data.digest.time', '08:00');
    runDigests($this, '2026-11-30 08:00:00 UTC');
    expect(memberDigests($this))->toHaveCount(1);
});
