<?php

declare(strict_types=1);

use App\Modules\Notifications\Application\Actions\SendDigests;
use App\Modules\Notifications\Application\Actions\SendNotificationEmails;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Notifications\Domain\MailRejected;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M2.4 (spec 10): e-mail goes only through ventMail (the Mailer), in the recipient's language; the
 * summary at the person's own time and days. M6.10 (Figma 160:26327): no e-mail per event any more —
 * the Inbox always, the browser push, and the summary e-mail are the three channels.
 */
final class CapturingMailer implements Mailer
{
    /** @var list<array{template: string, to: string, locale: string, variables: array<string, mixed>, key: string}> */
    public array $sent = [];

    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
    {
        $this->sent[] = ['template' => $template, 'to' => $to, 'locale' => $locale, 'variables' => $variables, 'key' => $idempotencyKey];
    }
}

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-26 10:00:00 UTC'));
    $this->mail = new CapturingMailer;
    $this->app->instance(Mailer::class, $this->mail);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch'])->assertCreated()->json('data');
    $this->task = $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hero copy', 'project_id' => $this->project['id']])->assertCreated()->json('data');
    app(DrainOutbox::class)->handle(500);
});

function sendMail(object $test, string $at = '2026-11-26 10:00:00 UTC'): int
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => app(SendNotificationEmails::class)->run(DB::connection(), new DateTimeImmutable($at)));
}

function assignTo(object $test, string $sub): void
{
    $test->actingAs(Api::user($test->t['owner']));
    $version = Api::inScope($test->ws, $test->t['owner'], fn () => (int) DB::table('tasks')->where('id', $test->task['id'])->value('version'));
    $test->patchJson(Api::url($test->ws, "tasks/{$test->task['id']}"), ['assignee_sub' => $sub], Api::ifMatch($version))->assertOk();
    app(DrainOutbox::class)->handle(500);
}

function commentOn(object $test, string $as, string $text): void
{
    $test->actingAs(Api::user($as));
    $body = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    $test->withHeaders(Api::key())->postJson(Api::url($test->ws, "tasks/{$test->task['id']}/comments"), ['body' => $body])->assertCreated();
    app(DrainOutbox::class)->handle(500);
}

describe('no e-mail per event — M6.10 (Figma 160:26327: e-mail comes only as the summary)', function () {
    it('queues no e-mail for an event, whatever was stored before — the Inbox has the line', function () {
        $this->actingAs(Api::user($this->t['member']));
        // An old client still sending the e-mail column changes nothing.
        $this->putJson('/api/v1/me/notification-settings', ['events' => ['assigned' => ['email' => true]]])->assertOk()
            ->assertJsonPath('data.events.assigned.email', false)
            ->assertJsonPath('data.events.assigned.app', true);
        assignTo($this, $this->t['member']);
        commentOn($this, $this->t['member2'], 'First');

        expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notification_deliveries')->where('channel', 'email')->count()))->toBe(0)
            ->and(sendMail($this))->toBe(0)
            ->and($this->mail->sent)->toBe([])
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notifications')->where('sub', $this->t['member'])->where('kind', 'assigned')->whereNull('archived_at')->count()))->toBe(1);
    });

    it('skips an e-mail queued before the change instead of sending it', function () {
        assignTo($this, $this->t['member']);
        Api::inScope($this->ws, $this->t['owner'], function () {
            $line = DB::table('notifications')->where('sub', $this->t['member'])->where('kind', 'assigned')->value('id');
            DB::table('notification_deliveries')->insert([
                'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'notification_id' => $line, 'sub' => $this->t['member'], 'channel' => 'email',
                'dedupe_key' => 'legacy:'.$line, 'available_at' => now(), 'created_at' => now(),
            ]);
        });

        expect(sendMail($this))->toBe(0)
            ->and($this->mail->sent)->toBe([])
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notification_deliveries')->where('channel', 'email')->value('status')))->toBe('skipped');
    });
});

describe('review fixes — M2', function () {
    it('keeps the digest for later when ventMail fails, and still sends the others', function () {
        $this->actingAs(Api::user($this->t['owner']));
        foreach ([$this->t['member'], $this->t['owner']] as $sub) {
            $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Due today', 'project_id' => $this->project['id'], 'assignee_sub' => $sub, 'due_on' => '2026-11-26'])->assertCreated();
        }
        $failing = new class implements Mailer
        {
            public array $sent = [];

            public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
            {
                if (count($this->sent) === 0) {
                    $this->sent[] = 'boom';
                    throw new RuntimeException('ventMail down');
                }
                $this->sent[] = $to;
            }
        };
        $this->app->instance(Mailer::class, $failing);
        Api::inScope($this->ws, $this->t['owner'], fn () => app(SendDigests::class)->run(DB::connection(), new DateTimeImmutable('2026-11-26 08:00:00 UTC')));

        expect(count($failing->sent))->toBe(2)
            ->and(DB::table('digest_runs')->where('local_date', '2026-11-26')->whereIn('sub', [$this->t['member'], $this->t['owner']])->count())->toBe(1); // the failed one may run again
    });

    it('does not try every hour a digest ventMail refused for good', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $this->withHeaders(Api::key())->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Due today', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member'], 'due_on' => '2026-11-26'])->assertCreated();
        $refusing = new class implements Mailer
        {
            public int $tries = 0;

            public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
            {
                $this->tries++;
                throw new MailRejected(422, 'SUPPRESSED');
            }
        };
        $this->app->instance(Mailer::class, $refusing);
        foreach (['08:00', '09:00'] as $hour) {
            Api::inScope($this->ws, $this->t['owner'], fn () => app(SendDigests::class)->run(DB::connection(), new DateTimeImmutable("2026-11-26 {$hour}:00 UTC")));
        }
        expect($refusing->tries)->toBe(1);
    });

    it('saves a subset of weekdays as it is', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => true, 'time' => '08:00', 'days' => [1, 3]]])->assertOk()
            ->assertJsonPath('data.digest.days', [1, 3]);
    });
});

describe('the daily digest — M2.4', function () {
    beforeEach(function () {
        assignTo($this, $this->t['member']);
        $this->actingAs(Api::user($this->t['owner']));
        $version = Api::inScope($this->ws, $this->t['owner'], fn () => (int) DB::table('tasks')->where('id', $this->task['id'])->value('version'));
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['due_on' => '2026-11-26'], Api::ifMatch($version))->assertOk();
    });

    $digest = fn (object $test, string $at) => Api::inScope($test->ws, $test->t['owner'], fn () => app(SendDigests::class)->run(DB::connection(), new DateTimeImmutable($at)));

    it('arrives at the person\'s hour, on their days, once a day, with today\'s tasks', function () use ($digest) {
        $this->mail->sent = [];
        expect($digest($this, '2026-11-26 07:00:00 UTC'))->toBe(0); // 07:00, not 08:00
        $digest($this, '2026-11-26 08:00:00 UTC');
        $digest($this, '2026-11-26 08:00:00 UTC');
        $mine = collect($this->mail->sent)->where('template', 'venttask_digest')->where('to', $this->t['member'].'@example.test')->values();
        expect($mine)->toHaveCount(1)
            ->and($mine[0]['variables']['subject'])->toBe('Your day: 1 item')
            ->and($mine[0]['variables']['tasks'])->toBe("Due today · 1\nHero copy") // M6.7: every section as plain lines
            ->and($mine[0]['key'])->toBe("digest:{$this->t['member']}:2026-11-26");
        expect($digest($this, '2026-11-28 08:00:00 UTC'))->toBe(0); // Saturday
    });

    it('stays silent when the digest is off or there is nothing due', function () use ($digest) {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => false, 'time' => '08:00', 'days' => [1, 2, 3, 4, 5]]])->assertOk();
        $this->mail->sent = [];
        $digest($this, '2026-11-26 08:00:00 UTC');

        expect(collect($this->mail->sent)->where('template', 'venttask_digest')->whereIn('to', [$this->t['member'].'@example.test', $this->t['owner'].'@example.test'])->all())->toBe([]); // off; the owner has nothing due
    });
});

describe('out of office — M6.1', function () {
    $away = function (object $test, bool $inboxOnly = true, bool $pauseDigest = true): void {
        DB::table('user_out_of_office')->insert(['sub' => $test->t['member'], 'starts_on' => '2026-11-25', 'ends_on' => '2026-11-27', 'inbox_only' => $inboxOnly, 'pause_digest' => $pauseDigest, 'created_at' => now(), 'updated_at' => now()]);
    };

    it('skips the digest while away', function () use ($away) {
        assignTo($this, $this->t['member']);
        $this->actingAs(Api::user($this->t['owner']));
        $version = Api::inScope($this->ws, $this->t['owner'], fn () => (int) DB::table('tasks')->where('id', $this->task['id'])->value('version'));
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['due_on' => '2026-11-26'], Api::ifMatch($version))->assertOk();
        $away($this);
        $this->mail->sent = [];

        Api::inScope($this->ws, $this->t['owner'], fn () => app(SendDigests::class)->run(DB::connection(), new DateTimeImmutable('2026-11-26 08:00:00 UTC')));
        expect(collect($this->mail->sent)->where('template', 'venttask_digest')->where('to', $this->t['member'].'@example.test')->all())->toBe([]);
    });
});
