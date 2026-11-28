<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.7: consent is ventCookie's (one capability, one owner). On public pages its loader is the first
 * script of <head>, pinned with SRI, never async or deferred; the app itself carries no tracking,
 * so signed-in pages get no loader. Without a token or SRI hash nothing loads.
 */
function cookieOn(): void
{
    config(['venttask.ventcookie' => [
        'domain_token' => 'vc_dom_test',
        'loader_src' => 'https://cookie.ventureco.app/cdn/v1/loader.js',
        'loader_sri' => 'sha384-test',
        'public_routes' => ['signed-out'],
    ]]);
}

function firstHeadScript(string $html): string
{
    preg_match('/<head>(.*?)<\/head>/s', $html, $head);
    preg_match('/<script\b[^>]*>/', $head[1] ?? '', $script);

    return $script[0] ?? '';
}

it('makes the loader the first script of a public page head, pinned and blocking', function () {
    cookieOn();
    $html = (string) $this->get('/signed-out')->assertOk()->getContent();
    $script = firstHeadScript($html);

    expect($script)->toContain('src="https://cookie.ventureco.app/cdn/v1/loader.js"')
        ->toContain('data-vc-token="vc_dom_test"')
        ->toContain('integrity="sha384-test"')
        ->toContain('crossorigin="anonymous"')
        ->not->toContain('async')
        ->not->toContain('defer');
});

it('loads nothing on a signed-in page: the app itself tracks no one', function () {
    cookieOn();
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));

    expect((string) $this->get("/w/{$t['ws']['slug']}")->getContent())->not->toContain('cookie.ventureco.app');
});

it('loads nothing without a token or an SRI hash', function () {
    cookieOn();
    config(['venttask.ventcookie.loader_sri' => '']);
    expect((string) $this->get('/signed-out')->getContent())->not->toContain('cookie.ventureco.app');
});

it('lets the public page reach ventCookie under the CSP, and no other page', function () {
    cookieOn();
    $csp = (string) $this->get('/signed-out')->headers->get('Content-Security-Policy');
    expect($csp)->toMatch("/script-src 'self' https:\/\/cookie\.ventureco\.app/")
        ->toContain('https://cookie.ventureco.app')
        ->not->toMatch('/google|gstatic/');

    expect((string) $this->get('/offline/en')->headers->get('Content-Security-Policy'))->not->toContain('cookie.ventureco.app');
});

it('offers the cookie settings link on the public page when ventCookie is on', function () {
    cookieOn();
    $this->get('/signed-out')->assertInertia(fn ($p) => $p->where('cookieSettings', true));
    config(['venttask.ventcookie.domain_token' => '']);
    $this->get('/signed-out')->assertInertia(fn ($p) => $p->where('cookieSettings', false));
});
