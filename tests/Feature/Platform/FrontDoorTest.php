<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * The front door (owner decision 2026-12-26): the ventSuite has one marketing landing, on
 * ventureco.app — task.ventureco.app opens the app itself. A guest goes on to the ventSSO sign-in
 * (through /app, so the sign-in comes back there), a signed-in person into the app, and an invitee
 * who opened their link back to it. The old per-language landing addresses lead to the same door.
 */
it('takes a visitor straight into the app, which starts the ventSSO sign-in', function () {
    $this->get('/')->assertRedirect('/app');
    $this->get('/app')->assertRedirect('/auth/redirect');
});

it('serves no marketing page any more', function () {
    $html = (string) $this->withHeader('Accept-Language', 'hu-HU,hu;q=0.9')->followingRedirects()->get('/')->getContent();

    expect($html)->not->toContain('Kész a munka.')->not->toContain('hreflang');
});

it('takes a signed-in person straight into the app', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']))->get('/')->assertRedirect('/app');
});

it('sends the old language addresses to the front door, for good', function (string $locale) {
    $this->get("/{$locale}")->assertStatus(301)->assertRedirect('/');
})->with(['en', 'hu', 'de', 'ru', 'es']);

it('leads an invitee who opened their link back to it, not to a plain sign-in', function (string $path) {
    $this->withSession(['url.intended' => url($path)])->get('/')->assertRedirect($path);
})->with([
    'invite link' => ['/join/'.str_repeat('a', 32)],
    'invitation' => ['/invite/'.str_repeat('B', 48)],
]);

it('leads nowhere else from a remembered address', function () {
    $this->withSession(['url.intended' => 'https://evil.example/join/'.str_repeat('a', 32)])->get('/')->assertRedirect('/app');
    $this->withSession(['url.intended' => url('/w/acme')])->get('/')->assertRedirect('/app');
});

it('keeps the invite-link page open to a signed-out invitee', function () {
    $token = str_repeat('a', 32);
    $this->get("/join/{$token}")->assertOk()->assertInertia(fn ($p) => $p->component('Invite/Welcome')->where('kind', 'link'));
    expect(session('url.intended'))->toBe(url("/join/{$token}"));
});

it('has dropped the landing-only paste address (the app has its own "Have an invite link?")', function () {
    $this->get('/join-link?link='.urlencode('https://task.ventureco.app/join/'.str_repeat('A1', 16)))->assertNotFound();
});
