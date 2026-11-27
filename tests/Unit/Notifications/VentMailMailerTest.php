<?php

declare(strict_types=1);

use App\Modules\Notifications\Infrastructure\VentMailMailer;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

// M2.4: ventMail's Messages API — a stored template, its variables, the transactional channel, once.
it('posts the stored template with its variables and an Idempotency-Key', function () {
    Http::fake(['mail.test/*' => Http::response(['id' => 'm1'], 202)]);
    (new VentMailMailer(app(Factory::class), 'https://mail.test', 'key-1', 'ventTask <notify@task.test>'))
        ->send('venttask_notification', 'a@example.test', 'hu', ['subject' => 'Szia', 'excerpt' => null], 'mail:01');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://mail.test/v1/messages'
            && $request->hasHeader('Idempotency-Key', 'mail:01')
            && $request->hasHeader('Authorization', 'Bearer key-1')
            && $request['channel'] === 'transactional' && $request['template'] === 'venttask_notification'
            && $request['to'] === 'a@example.test' && $request['v:locale'] === 'hu'
            && $request['vars[subject]'] === 'Szia' && $request['vars[excerpt]'] === '';
    });
});

it('fails loudly when ventMail refuses, so the delivery stays pending', function () {
    Http::fake(['mail.test/*' => Http::response(['message' => 'no'], 422)]);
    (new VentMailMailer(app(Factory::class), 'https://mail.test', 'key-1', 'x'))->send('t', 'a@example.test', 'en', [], 'k');
})->throws(RequestException::class);
