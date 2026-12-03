<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M8.0 (invited onboarding): /auth/redirect carries an optional, validated login_hint and prompt to
 * ventSSO; a failed or replayed callback never ends on a 500 — it starts the sign-in again once, and
 * a refusal (access_denied) gets its own page with "Try again".
 */
function authorizeQuery(string $location): array
{
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query;
}

describe('/auth/redirect — M8.0', function () {
    it('passes a valid login_hint and prompt to ventSSO', function (string $prompt) {
        $location = $this->get('/auth/redirect?'.http_build_query(['login_hint' => 'kata@example.test', 'prompt' => $prompt]))
            ->assertRedirect()->headers->get('Location');

        expect($location)->toStartWith(rtrim((string) config('services.ventsso.base_url'), '/').'/oauth/authorize')
            ->and(authorizeQuery($location))->toMatchArray(['login_hint' => 'kata@example.test', 'prompt' => $prompt]);
    })->with(['login', 'select_account']);

    it('drops a login_hint that is no e-mail address and any other prompt', function (array $query) {
        $location = $this->get('/auth/redirect?'.http_build_query($query))->assertRedirect()->headers->get('Location');

        expect(authorizeQuery($location))->not->toHaveKey('login_hint')->not->toHaveKey('prompt');
    })->with([
        'not an address' => [['login_hint' => 'not-an-email', 'prompt' => 'none']],
        'too long' => [['login_hint' => str_repeat('a', 250).'@example.test', 'prompt' => 'consent']],
        'an array' => [['login_hint' => ['a@example.test'], 'prompt' => ['login']]],
        'nothing' => [[]],
    ]);

    it('never writes the hinted address to a log', function () {
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = json_encode([$message->message, $message->context]);
        });
        $this->get('/auth/redirect?login_hint=secret-person%40example.test')->assertRedirect();

        expect(implode("\n", $lines))->not->toContain('secret-person');
    });
});

describe('/auth/callback failures — M8.0', function () {
    it('shows a friendly page with Try again when the person refused on ventSSO', function () {
        $this->withSession(['url.intended' => url('/invite/'.str_repeat('a', 48))])
            ->get('/auth/callback?error=access_denied&state=x')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Auth/SignInFailed')->where('reason', 'denied')->where('retryUrl', '/auth/redirect'))
            ->assertSessionHas('url.intended', url('/invite/'.str_repeat('a', 48)));
        $this->assertGuest();
    });

    it('starts the sign-in again once on a stale state, keeping where the person was going and the hint', function () {
        Socialite::shouldReceive('driver->user')->andThrow(new InvalidStateException);
        $intended = url('/join/'.str_repeat('b', 32));
        $hint = ['login_hint' => 'kata@example.test', 'prompt' => 'login'];

        $this->withSession(['url.intended' => $intended, 'sso.authorize' => $hint])
            ->get('/auth/callback?code=used&state=old')
            ->assertRedirect('/auth/redirect?prompt=login&login_hint=kata%40example.test')
            ->assertSessionHas('url.intended', $intended)
            ->assertSessionHas('sso.restarted', true);

        // A second failure in a row: no loop — the page with Try again.
        $this->get('/auth/callback?code=used&state=old')
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Auth/SignInFailed')->where('reason', 'expired')->where('retryUrl', '/auth/redirect?prompt=login&login_hint=kata%40example.test'))
            ->assertSessionMissing('sso.restarted');
    });

    it('starts again once on any other error ventSSO sends back', function () {
        $this->withSession(['sso.authorize' => []])->get('/auth/callback?error=server_error&state=x')->assertRedirect('/auth/redirect');
        $this->get('/auth/callback?error=server_error&state=x')->assertOk()->assertInertia(fn ($p) => $p->component('Auth/SignInFailed')->where('reason', 'expired'));
    });

    it('starts again once when ventSSO\'s token endpoint fails or cannot be reached', function () {
        $request = new Request('POST', 'https://sso.example.test/oauth/token');
        Socialite::shouldReceive('driver->user')->andThrow(new ServerException('down', $request, new Response(503)));

        $this->withSession(['sso.authorize' => []])->get('/auth/callback?code=c&state=s')->assertRedirect('/auth/redirect');
        $this->get('/auth/callback?code=c&state=s')->assertOk()->assertInertia(fn ($p) => $p->component('Auth/SignInFailed'));
    });

    it('does not restart when the browser kept no session — no endless back and forth', function () {
        Socialite::shouldReceive('driver->user')->andThrow(new InvalidStateException);

        $this->get('/auth/callback?code=c&state=s')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Auth/SignInFailed')->where('reason', 'expired')->where('retryUrl', '/auth/redirect'));
    });

    it('forgets the restart once the sign-in succeeds', function () {
        $sub = Tenancy::sub();
        $user = (new SocialiteUser)->setRaw(['sub' => $sub, 'email_verified' => true])->map(['id' => $sub, 'name' => 'N', 'email' => $sub.'@example.test']);
        Socialite::shouldReceive('driver->user')->andReturn($user);

        $this->withSession(['sso.restarted' => true, 'sso.authorize' => ['prompt' => 'login']])
            ->get('/auth/callback?code=fresh&state=s')
            ->assertRedirect('/app')
            ->assertSessionMissing('sso.restarted')
            ->assertSessionMissing('sso.authorize');
        $this->assertAuthenticated();
    });
});
