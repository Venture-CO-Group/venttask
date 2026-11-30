<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.9 (UI/UX 5.12, Figma 124:12012, 125:12347, 125:12493): the public landing, rendered on the
 * server (no app bundle) in five languages, with the entry zone in the nav, the hero card and the
 * closing CTA — and its states: signed out, signed in, arrived with an invite link.
 */
it('serves the landing to a visitor, server-rendered, in the browser\'s language', function () {
    $html = (string) $this->withHeader('Accept-Language', 'hu-HU,hu;q=0.9')->get('/')->assertOk()->getContent();

    expect($html)->toContain('<html lang="hu"')
        ->toContain('Kész a munka.')
        ->toContain('href="/auth/redirect"')            // Sign in, never behind a menu
        ->toContain('Belépés ventSSO-val')
        ->toContain('rel="alternate" hreflang="de" href="'.url('/de').'"')
        ->not->toContain('/build/assets/app-');          // no app bundle on the landing
});

it('serves each language on its own address', function (string $locale, string $title) {
    $this->get("/{$locale}")->assertOk()->assertSee($title, false);
})->with([
    ['en', 'Tasks done.'], ['hu', 'Kész a munka.'], ['de', 'Aufgaben erledigt.'], ['ru', 'Задачи сделаны.'], ['es', 'Tareas hechas.'],
]);

it('sends a signed-in person from the front door into the app', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']))->get('/')->assertRedirect('/app');
});

it('greets a signed-in person by name on a language page, with the way back in', function () {
    $t = Api::team();
    $html = (string) $this->actingAs(Api::user($t['owner']))->get('/en')->assertOk()->getContent();

    expect($html)->toContain('Open ventTask')->toContain('href="/app"')->not->toContain('Start free — no card');
});

it('offers to accept the invitation to someone who came with an invite link', function () {
    $html = (string) $this->withSession(['url.intended' => url('/join/'.str_repeat('a', 32))])->get('/en')->assertOk()->getContent();

    expect($html)->toContain('Accept invitation');
});

it('opens a pasted invite link, and refuses anything else', function () {
    $token = str_repeat('A1', 16);
    $this->get('/join-link?link='.urlencode("https://task.ventureco.app/join/{$token}"))->assertRedirect("/join/{$token}");
    $this->get('/join-link?link='.urlencode('https://evil.example/x'))->assertRedirect('/?invite=invalid#entry');
});

it('shows every feature free, not invented prices', function () {
    $html = (string) $this->get('/en')->getContent();

    expect($html)->toContain('Free while we launch')->not->toContain('1 990 Ft');
});

it('serves the terms, the privacy notice and the DPA, without raw HTML', function (string $doc, string $locale, string $heading) {
    $html = (string) $this->get("/legal/{$doc}/{$locale}")->assertOk()->getContent();
    expect($html)->toContain($heading)->not->toContain('<script>alert');
})->with([
    ['terms', 'hu', 'Általános Szerződési Feltételek'],
    ['privacy', 'en', 'ventTask'],
    ['dpa', 'de', 'ventTask'],
]);

it('states the AI assistant and the public form terms in every legal text (H45, H58)', function (string $doc, string $locale, array $phrases) {
    $html = (string) $this->get("/legal/{$doc}/{$locale}")->assertOk()->getContent();
    foreach ($phrases as $phrase) {
        expect($html)->toContain($phrase);
    }
})->with([
    ['privacy', 'hu', ['Az AI-asszisztens (Claude)', 'Nyilvános űrlapok beküldői', '12 hónappal', '13 hónap', 'Anthropic, PBC']],
    ['privacy', 'en', ['The AI assistant (Claude)', 'People who submit public forms', '12 months', '13 months', 'Anthropic, PBC']],
    ['terms', 'hu', ['Az AI-asszisztens', 'Nyilvános űrlap']],
    ['terms', 'en', ['The AI assistant', 'Public forms']],
    ['dpa', 'hu', ['AI-asszisztens', 'Nyilvános űrlapok', 'Anthropic, PBC']],
    ['dpa', 'es', ['AI assistant', 'Public forms', 'Anthropic, PBC']],
]);

it('carries the ventCookie domain-verification token on the landing page, and nothing without one', function () {
    config(['venttask.ventcookie.site_verification' => 'ventcookie-site-verification=abc123']);
    expect($this->get('/en')->getContent())->toContain('<meta name="ventcookie-site-verification" content="ventcookie-site-verification=abc123">');

    config(['venttask.ventcookie.site_verification' => '']);
    expect($this->get('/en')->getContent())->not->toContain('ventcookie-site-verification');
});
