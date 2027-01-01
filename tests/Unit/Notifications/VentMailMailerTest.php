<?php

declare(strict_types=1);

use App\Modules\Notifications\Domain\MailRejected;
use App\Modules\Notifications\Infrastructure\VentMailMailer;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

function ventMail(): VentMailMailer
{
    return new VentMailMailer(app(Factory::class), 'https://mail.test', 'key-1', 'ventTask <notify@task.test>');
}

// ventMail's OpenAPI: POST /v1/messages, a stored template, o:channel, t:variables, Idempotency-Key.
it('posts the stored template with its subject, the variables for rendering only, and an Idempotency-Key', function () {
    Http::fake(['mail.test/*' => Http::response(['id' => 'm1'], 202)]);
    ventMail()->send('venttask_invitation', 'a@example.test', 'hu', ['subject' => 'Szia', 'cta_url' => 'https://t/invite/secret', 'note' => null], 'invitation:01');

    Http::assertSent(function (Request $request): bool {
        $render = json_decode((string) $request['t:variables'], true);

        return $request->url() === 'https://mail.test/v1/messages'
            && $request->hasHeader('Idempotency-Key', 'invitation:01')
            && $request->hasHeader('Authorization', 'Bearer key-1')
            && $request['o:channel'] === 'transactional' && $request['template'] === 'venttask_invitation'
            && $request['to'] === 'a@example.test' && $request['subject'] === 'Szia' && $request['v:locale'] === 'hu'
            && $render === ['subject' => 'Szia', 'cta_url' => 'https://t/invite/secret', 'note' => '']
            // The link with its token is never a stored, echoed variable.
            && ! str_contains(json_encode($request->data(), JSON_UNESCAPED_SLASHES) ?: '', '"v:cta_url"');
    });
});

it('puts the invited address on the wire as t:variables.recipient, never as a stored v: variable', function () {
    Http::fake(['mail.test/*' => Http::response(['id' => 'm1'], 202)]);
    ventMail()->send('venttask_invitation', 'a@example.test', 'hu', ['subject' => 'Szia', 'recipient' => 'a@example.test'], 'invitation:02');

    Http::assertSent(fn (Request $request): bool => (json_decode((string) $request['t:variables'], true)['recipient'] ?? null) === 'a@example.test'
        && $request['to'] === 'a@example.test' && ! isset($request['v:recipient']));
});

it('takes a key already used for a letter as sent', function () {
    Http::fake(['mail.test/*' => Http::response(['error' => ['code' => 'IDEMPOTENCY_KEY_REUSED']], 409)]);
    ventMail()->send('t', 'a@example.test', 'en', [], 'mail:01');
    Http::assertSentCount(1);
});

it('gives up for good on a refusal that a retry cannot fix', function (int $status, string $code) {
    Http::fake(['mail.test/*' => Http::response(['error' => ['code' => $code]], $status)]);
    expect(fn () => ventMail()->send('t', 'a@example.test', 'en', [], 'mail:01'))
        ->toThrow(fn (MailRejected $e) => expect($e->status)->toBe($status)->and($e->reason)->toBe($code));
    Http::assertSentCount(1);
})->with([[422, 'SUPPRESSED'], [422, 'NO_CONSENT'], [400, 'UNKNOWN_TEMPLATE']]);

it('leaves transient trouble to the next run', function (int $status, string $code) {
    Http::fake(['mail.test/*' => Http::response(['error' => ['code' => $code]], $status)]);
    expect(fn () => ventMail()->send('t', 'a@example.test', 'en', [], 'mail:01'))->toThrow(RequestException::class);
})->with([[503, 'UNAVAILABLE'], [429, 'RATE_LIMITED'], [409, 'IN_PROGRESS'], [422, 'QUOTA_EXCEEDED'], [422, 'DOMAIN_UNVERIFIED'], [422, 'SENDING_RESTRICTED'], [401, 'UNAUTHENTICATED'], [403, 'INSUFFICIENT_SCOPE']]);
