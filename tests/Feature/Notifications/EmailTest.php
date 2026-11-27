<?php

declare(strict_types=1);

use App\Modules\Notifications\Application\Actions\SendDigests;
use App\Modules\Notifications\Application\Actions\SendNotificationEmails;
use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M2.4 (spec 10): e-mail goes only through ventMail (the Mailer), in the recipient's language,
 * never in their quiet hours, comments on one task together, each once; the daily digest at the
 * person's own hour and days.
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

describe('notification e-mails — M2.4', function () {
    it('sends an assignment in the recipient\'s language, once', function () {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['locale' => 'hu']);
        assignTo($this, $this->t['member']);

        expect(sendMail($this))->toBe(1)
            ->and(sendMail($this))->toBe(0)
            ->and($this->mail->sent)->toHaveCount(1);
        $mail = $this->mail->sent[0];
        expect($mail)->toMatchArray(['template' => 'venttask_notification', 'to' => $this->t['member'].'@example.test', 'locale' => 'hu'])
            ->and($mail['variables']['subject'])->toBe('Test '.$this->t['owner'].' hozzád rendelte: Hero copy')
            ->and($mail['variables']['cta_url'])->toEndWith("/w/{$this->ws['slug']}?task={$this->task['id']}")
            ->and($mail['key'])->toStartWith('mail:');
    });

    it('waits until the quiet hours end, in the person\'s own time zone', function () {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => 'Europe/Budapest']);
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/notification-settings', ['quiet' => ['enabled' => true, 'from' => '20:00', 'to' => '08:00']])->assertOk();
        assignTo($this, $this->t['member']);

        expect(sendMail($this, '2026-11-26 21:30:00 UTC'))->toBe(0) // 22:30 in Budapest
            ->and(sendMail($this, '2026-11-27 06:30:00 UTC'))->toBe(0) // still 07:30 there
            ->and(sendMail($this, '2026-11-27 07:00:00 UTC'))->toBe(1); // 08:00 there
    });

    it('waits 15 minutes with comments and sends them in one e-mail', function () {
        assignTo($this, $this->t['member']);
        sendMail($this);
        $this->mail->sent = [];
        commentOn($this, $this->t['member2'], 'First');
        commentOn($this, $this->t['admin'], 'Second'); // the member hears all three
        commentOn($this, $this->t['member2'], 'Third');

        expect(sendMail($this, '2026-11-26 10:05:00 UTC'))->toBe(0)
            ->and(sendMail($this, '2026-11-26 10:16:00 UTC'))->toBeGreaterThan(0);
        $toMember = collect($this->mail->sent)->where('to', $this->t['member'].'@example.test')->values();
        expect($toMember)->toHaveCount(1)
            ->and($toMember[0]['variables']['subject'])->toBe('3 new comments on Hero copy');
    });

    it('sends nothing to someone who turned e-mail off, or who no longer sees the task', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/notification-settings', ['events' => ['assigned' => ['app' => true, 'email' => false]]])->assertOk();
        assignTo($this, $this->t['member']);
        assignTo($this, $this->t['member2']);
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('projects')->where('id', $this->project['id'])->update(['visibility' => 'private']));

        expect(sendMail($this))->toBe(0)
            ->and($this->mail->sent)->toBe([])
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('notification_deliveries')->where('status', 'skipped')->count()))->toBe(1);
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
            ->and($mine[0]['variables']['subject'])->toBe('Your day: 1 task')
            ->and($mine[0]['variables']['tasks'])->toBe('Hero copy — Alpha')
            ->and($mine[0]['key'])->toBe("digest:{$this->t['member']}:2026-11-26");
        expect($digest($this, '2026-11-28 08:00:00 UTC'))->toBe(0); // Saturday
    });

    it('stays silent when the digest is off or there is nothing due', function () use ($digest) {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson('/api/v1/me/notification-settings', ['digest' => ['enabled' => false, 'time' => '08:00', 'days' => [1, 2, 3, 4, 5]]])->assertOk();
        $this->mail->sent = [];
        $digest($this, '2026-11-26 08:00:00 UTC');

        expect(collect($this->mail->sent)->where('template', 'venttask_digest')->all())->toBe([]); // nobody else has a task today
    });
});
