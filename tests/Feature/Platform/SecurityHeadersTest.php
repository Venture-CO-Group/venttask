<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.6 / HUMAN-QUEUE H32: every answer carries the app's own security headers — a Content Security
 * Policy that allows only this origin, its WebSocket and the file store's presigned endpoint; HSTS
 * once served over https in production — whatever sits in front of it.
 */
it('sends a strict Content Security Policy and the hardening headers on pages and API answers', function () {
    config(['venttask.files.s3.public_endpoint' => 'https://s3.eu-central-2.wasabisys.com']);
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));

    foreach ([$this->get("/w/{$t['ws']['slug']}"), $this->getJson(Api::url($t['ws'], 'labels'))] as $response) {
        $csp = (string) $response->headers->get('Content-Security-Policy');
        expect($csp)->toContain("default-src 'self'")
            ->toContain("script-src 'self'")
            ->toContain("object-src 'none'")
            ->toContain("frame-ancestors 'none'")
            ->toContain("base-uri 'self'")
            ->toContain('https://s3.eu-central-2.wasabisys.com')
            ->not->toContain("'unsafe-eval'")
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
            ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
            ->and((string) $response->headers->get('Permissions-Policy'))->toContain('camera=()')
            ->and((string) $response->headers->get('Cross-Origin-Opener-Policy'))->toBe('same-origin');
    }
    // No script may come from anywhere but this origin.
    expect((string) $this->get('/offline/en')->headers->get('Content-Security-Policy'))->toMatch("/script-src 'self'(;|$)/");
});

it('sends the headers on an error answer too', function () {
    expect($this->get('/w/no-such-workspace')->headers->get('X-Frame-Options'))->toBe('DENY');
});

it('lets the logout form leave for ventSSO, and nowhere else', function () {
    $csp = (string) $this->get('/offline/en')->headers->get('Content-Security-Policy');

    expect($csp)->toContain("form-action 'self' ".config('services.ventsso.base_url'));
});

it('pins https with HSTS in production, and not on plain http while developing', function () {
    expect($this->get('/offline/en')->headers->has('Strict-Transport-Security'))->toBeFalse();

    $this->app['env'] = 'production';
    try {
        $response = $this->get(str_replace('http://', 'https://', url('/offline/en')));
        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000; includeSubDomains');
    } finally {
        $this->app['env'] = 'testing';
    }
});
