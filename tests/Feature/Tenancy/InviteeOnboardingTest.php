<?php

declare(strict_types=1);

use App\Modules\Notifications\Domain\Contracts\Mailer;
use App\Modules\Platform\Infrastructure\Logging\RedactSecretPaths;
use App\Modules\Tenancy\Http\Controllers\InvitationPageController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M8.0 (invited onboarding): a signed-out invitee lands on a public page that says who invited them
 * where, and signs in (or signs up) with the invited address; back on the accept page afterwards.
 * /app leads an invitee without a workspace to the invitation; an unconfirmed address and another
 * account each get their own way out; a resent link leads to the invitation that replaced it.
 */
final class OnboardingMailer implements Mailer
{
    /** @var list<array{template: string, to: string, locale: string, variables: array<string, mixed>}> */
    public array $sent = [];

    public function send(string $template, string $to, string $locale, array $variables, string $idempotencyKey): void
    {
        $this->sent[] = ['template' => $template, 'to' => $to, 'locale' => $locale, 'variables' => $variables];
    }
}

beforeEach(function () {
    $this->mail = new OnboardingMailer;
    $this->app->instance(Mailer::class, $this->mail);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->newcomer = Tenancy::sub();
    Tenancy::profile($this->newcomer);
    $this->email = $this->newcomer.'@example.test';
});

function onboardingInvite(object $test, array $body): TestResponse
{
    return $test->withHeaders(Api::key())->postJson(Api::url($test->ws, 'invitations'), $body);
}

function onboardingToken(object $test): string
{
    $url = (string) end($test->mail->sent)['variables']['cta_url'];

    return substr($url, strrpos($url, '/') + 1);
}

function signedOut(object $test): void
{
    auth()->guard('web')->logout();
    $test->flushSession();
}

function linkToken(object $test): string
{
    $url = (string) $test->withHeaders(Api::key())->postJson(Api::url($test->ws, 'invite-link'), ['allowed_domain' => null])->assertSuccessful()->json('data.url');

    return substr($url, strrpos($url, '/') + 1);
}

describe('the signed-out invite page — M8.0', function () {
    it('says who invited them to which workspace, to which address, and signs in with that address', function () {
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        $token = onboardingToken($this);
        $owner = DB::table('user_profiles')->where('sub', $this->t['owner'])->value('name');
        signedOut($this);

        $res = $this->get('/invite/'.$token)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn ($p) => $p->component('Invite/Welcome')
                ->where('kind', 'invitation')->where('valid', true)
                ->where('workspace', 'Alpha')->where('invitedBy', $owner)
                ->where('email', fn (string $masked) => str_ends_with($masked, '@example.test') && $masked !== $this->email)
                ->where('signInUrl', '/invite/'.$token.'/sign-in')
                ->missing('invitation'));
        // The full address is not part of the page: only the masked one.
        expect(json_encode($res->viewData('page')['props']))->not->toContain('"role"')->not->toContain('"sub"')->not->toContain('"slug"')->not->toContain($this->newcomer.'@');
        $this->assertGuest();
        expect(session('url.intended'))->toBe(url('/invite/'.$token));

        // The button: on to ventSSO with the invited address as the hint, back to this link afterwards.
        $this->flushSession();
        $this->get('/invite/'.$token.'/sign-in')->assertRedirect('/auth/redirect?'.http_build_query(['login_hint' => $this->email]));
        expect(session('url.intended'))->toBe(url('/invite/'.$token));
        $this->get('/invite/'.str_repeat('Z', 48).'/sign-in')->assertRedirect('/auth/redirect');
    });

    it('never shows more than two letters of the address', function (string $email, string $masked) {
        $method = new ReflectionMethod(InvitationPageController::class, 'masked');

        expect($method->invoke(null, $email))->toBe($masked);
    })->with([
        ['kata@example.test', 'ka•••@example.test'],
        ['ab@example.test', 'a•••@example.test'],
        ['a@example.test', '•••@example.test'],
        ['ádám@example.test', 'ád•••@example.test'],
    ]);

    it('tells nothing about an unknown, expired or revoked token', function (string $case) {
        $id = onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->json('data.invited.0.id');
        $token = onboardingToken($this);
        if ($case === 'revoked') {
            $this->deleteJson(Api::url($this->ws, "invitations/{$id}"))->assertOk();
        }
        if ($case === 'expired') {
            $this->travel(8)->days();
        }
        signedOut($this);

        $this->get('/invite/'.($case === 'unknown' ? str_repeat('Z', 48) : $token))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn ($p) => $p->component('Invite/Welcome')->where('valid', false)
                ->where('workspace', null)->where('invitedBy', null)->where('email', null)->where('signInUrl', '/auth/redirect'));
    })->with(['unknown', 'expired', 'revoked']);

    it('names only the workspace for an invite link, and signs in without a hint', function () {
        $token = linkToken($this);
        signedOut($this);

        $this->get('/join/'.$token)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn ($p) => $p->component('Invite/Welcome')->where('kind', 'link')->where('valid', true)
                ->where('workspace', 'Alpha')->where('invitedBy', null)->where('email', null)->where('signInUrl', '/auth/redirect'));
        expect(session('url.intended'))->toBe(url('/join/'.$token));

        $this->get('/join/'.str_repeat('Q', 32))->assertOk()->assertInertia(fn ($p) => $p->where('valid', false)->where('workspace', null));
    });

    it('counts every signed-out try from an address, whatever the token', function () {
        signedOut($this);
        foreach (range(1, 30) as $i) {
            $this->get('/invite/'.str_pad((string) $i, 48, 'x'))->assertOk();
        }
        $this->get('/join/'.str_repeat('y', 32))->assertStatus(429);
    });

    it('keeps the signed-in pages as they were', function () {
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        $token = onboardingToken($this);
        $this->actingAs(Api::user($this->newcomer));

        $this->get('/invite/'.$token)->assertOk()->assertInertia(fn ($p) => $p->component('Invite/Accept')->where('invitation.for_me', true)->where('emailUnverified', false));
        $this->get('/join/'.linkTokenAs($this))->assertOk()->assertInertia(fn ($p) => $p->component('Invite/Join')->where('workspace.name', 'Alpha'));
    });

    it('keeps invite and join tokens out of log lines', function () {
        expect(RedactSecretPaths::redact('GET /invite/'.str_repeat('a', 48).' and /join/'.str_repeat('b', 32)))
            ->toBe('GET /invite/[redacted] and /join/[redacted]');
    });
});

function linkTokenAs(object $test): string
{
    $me = auth()->user();
    $test->actingAs(Api::user($test->t['owner']));
    $token = linkToken($test);
    $test->actingAs($me);

    return $token;
}

describe('/app for an invitee without a workspace — M8.0', function () {
    it('opens the one waiting invitation', function () {
        $id = onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->json('data.invited.0.id');
        $this->actingAs(Api::user($this->newcomer));

        $this->get('/app')->assertRedirect('/invitations/'.$id);
    });

    it('lists several waiting invitations on the create page', function () {
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        $other = Api::team('Beta');
        $this->actingAs(Api::user($other['owner']));
        $this->withHeaders(Api::key())->postJson(Api::url($other['ws'], 'invitations'), ['emails' => [$this->email], 'role' => 'guest'])->assertCreated();
        $this->actingAs(Api::user($this->newcomer));

        $this->get('/app')->assertOk()->assertInertia(fn ($p) => $p->component('Workspace/Create')
            ->has('invitations', 2)->where('workspaceLanguage', 'en'));
    });

    it('offers a new workspace when nothing waits, and never an expired invitation', function () {
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        $this->travel(8)->days();
        $this->actingAs(Api::user($this->newcomer));

        $this->get('/app')->assertOk()->assertInertia(fn ($p) => $p->component('Workspace/Create')->has('invitations', 0));
    });

    it('still opens the workspace of a member', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->get('/app')->assertRedirect('/w/'.$this->ws['slug']);
    });
});

describe('unconfirmed address and another account — M8.0', function () {
    it('tells an unconfirmed address apart from another account', function () {
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        $token = onboardingToken($this);
        DB::table('user_profiles')->where('sub', $this->newcomer)->update(['email' => null]); // ventSSO said: not verified
        $this->actingAs(Api::user($this->newcomer));

        $this->get('/invite/'.$token)->assertOk()->assertInertia(fn ($p) => $p->component('Invite/Accept')
            ->where('invitation.for_me', false)->where('emailUnverified', true));
        $this->get('/join/'.linkTokenAs($this))->assertOk()->assertInertia(fn ($p) => $p->component('Invite/Join')->where('emailUnverified', true));

        $this->actingAs(Api::user($this->t['member2']));
        $this->get('/invite/'.$token)->assertOk()->assertInertia(fn ($p) => $p->where('invitation.for_me', false)->where('emailUnverified', false));
    });

    it('signs out here and asks ventSSO for the invited address on another account', function (string $prompt) {
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        $token = onboardingToken($this);
        $this->actingAs(Api::user($this->t['member2']));

        $this->post("/invite/{$token}/sign-in-again", ['prompt' => $prompt])
            ->assertRedirect('/auth/redirect?'.http_build_query(['prompt' => $prompt, 'login_hint' => $this->email]));
        $this->assertGuest();
        expect(session('url.intended'))->toBe(url('/invite/'.$token));
    })->with(['select_account', 'login']);

    it('gives no hint for a token that leads nowhere, and asks the browser for a full visit from the app', function () {
        $this->actingAs(Api::user($this->t['member2']));

        $this->withHeaders(['X-Inertia' => 'true'])->post('/invite/'.str_repeat('Z', 48).'/sign-in-again', ['prompt' => 'select_account'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', url('/auth/redirect?prompt=select_account'));
        $this->assertGuest();
    });

    it('refuses any other prompt', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson('/invite/'.str_repeat('Z', 48).'/sign-in-again', ['prompt' => 'none'])->assertUnprocessable();
        $this->assertAuthenticated();
    });

    it('signs in again for an invite link without a hint', function () {
        $token = linkToken($this);
        $this->actingAs(Api::user($this->t['member2']));

        $this->post("/join/{$token}/sign-in-again", ['prompt' => 'select_account'])->assertRedirect('/auth/redirect?prompt=select_account');
        $this->assertGuest();
        expect(session('url.intended'))->toBe(url('/join/'.$token));
    });

    it('lets only a signed-in person sign in again', function () {
        signedOut($this);
        $this->post('/invite/'.str_repeat('Z', 48).'/sign-in-again', ['prompt' => 'login'])->assertRedirect('/auth/redirect');
    });
});

describe('an old link of a resent or renewed invitation — M8.0', function () {
    it('leads the addressed account to the invitation that replaced it', function () {
        $id = onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->json('data.invited.0.id');
        $old = onboardingToken($this);
        $this->travel(11)->minutes();
        $this->postJson(Api::url($this->ws, "invitations/{$id}/resend"))->assertOk();
        $this->actingAs(Api::user($this->newcomer));

        $this->get('/invite/'.$old)->assertRedirect('/invitations/'.$id);
    });

    it('leads to a new invitation after the old one expired and was sent again', function () {
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();
        $old = onboardingToken($this);
        $this->travel(8)->days();
        $id = onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->json('data.invited.0.id');
        $this->actingAs(Api::user($this->newcomer));

        $this->get('/invite/'.$old)->assertRedirect('/invitations/'.$id);
    });

    it('tells anyone else what it told before', function () {
        $id = onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->json('data.invited.0.id');
        $old = onboardingToken($this);
        $this->travel(11)->minutes();
        $this->postJson(Api::url($this->ws, "invitations/{$id}/resend"))->assertOk();
        $this->actingAs(Api::user($this->t['member2']));

        $this->get('/invite/'.$old)->assertOk()->assertInertia(fn ($p) => $p->component('Invite/Accept')->where('invitation', null));
    });
});

describe('the invitation e-mail — M8.0', function () {
    it('names the address to sign in or sign up with', function () {
        config(['venttask.ventmail.invitation_address_in_intro' => true]);
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member', 'locale' => 'hu'])->assertCreated();

        expect($this->mail->sent[0]['locale'])->toBe('hu')
            ->and($this->mail->sent[0]['variables']['intro'])->toContain($this->email)
            ->and($this->mail->sent[0]['variables']['recipient'])->toBe($this->email);
    });

    it('always sends the address as `recipient` — the name agreed with ventMail (manifest venttask.json)', function (bool $inIntro) {
        config(['venttask.ventmail.invitation_address_in_intro' => $inIntro]);
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();

        expect($this->mail->sent[0])->toMatchArray(['template' => 'venttask_invitation', 'to' => $this->email])
            ->and($this->mail->sent[0]['variables']['recipient'])->toBe($this->email)
            // The whole contract: a renamed or dropped variable would leave a hole in ventMail's template.
            ->and(array_keys($this->mail->sent[0]['variables']))->toBe(['subject', 'heading', 'intro', 'note', 'cta_label', 'cta_url', 'expires', 'footer', 'locale', 'recipient']);
    })->with(['the address in the intro too' => true, 'the template shows it' => false]);

    it('keeps the address in the intro until told that the live template shows it', function () {
        // The default itself, as on a server whose .env does not name it yet — not what this machine's .env says.
        $name = 'VENTMAIL_INVITATION_ADDRESS_IN_INTRO';
        [$env, $server, $process] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
        try {
            $config = require config_path('venttask.php');
        } finally {
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }

        expect($config['ventmail']['invitation_address_in_intro'])->toBeTrue(); // safe with the old template
    });

    it('leaves the address out of the intro once the template shows it, in every language', function (string $locale) {
        config(['venttask.ventmail.invitation_address_in_intro' => false]);
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'guest', 'locale' => $locale])->assertCreated();
        $intro = (string) $this->mail->sent[0]['variables']['intro'];

        expect($intro)->not->toContain($this->email)->not->toContain('@')->not->toContain('{')
            ->and($intro)->not->toContain('introShort')->toContain('Alpha')->toContain('Venture');
    })->with(['en', 'hu', 'de', 'ru', 'es']);

    it('writes in the inviter\'s own language when no language was chosen', function () {
        DB::table('user_profiles')->where('sub', $this->t['owner'])->update(['locale' => 'de']);
        onboardingInvite($this, ['emails' => [$this->email], 'role' => 'member'])->assertCreated();

        expect($this->mail->sent[0]['locale'])->toBe('de')
            ->and($this->mail->sent[0]['variables']['locale'])->toBe('de');
    });
});
