<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.5 (Figma 121:9984, 121:10462): a page a browser asks for fails with the app's own page in the
 * reader's language; API callers keep the JSON error format; every JSON answer names its build.
 */
it('answers a browser with the app\'s own not-found page, and an API caller with JSON', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $this->get('/w/no-such-workspace')->assertNotFound()->assertInertia(fn ($p) => $p->component('Errors/Status')->where('status', 404)->has('reference'));
    $this->get("/w/{$t['ws']['slug']}/p/01JZZZZZZZZZZZZZZZZZZZZZZZ")->assertNotFound()->assertInertia(fn ($p) => $p->component('Errors/Status'));
    $this->getJson("/api/v1/w/{$t['ws']['slug']}/tasks/01JZZZZZZZZZZZZZZZZZZZZZZZ")->assertNotFound()->assertJsonStructure(['message', 'errors', 'code']);
});

it('says which build answered every JSON response', function () {
    // The build's version is the asset manifest's hash; here a fixed one stands in for it.
    app()->bind(HandleInertiaRequests::class, fn () => new class extends HandleInertiaRequests
    {
        public function version(Request $request): ?string
        {
            return 'build-42';
        }
    });
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    expect($this->getJson(Api::url($t['ws'], 'labels'))->headers->get('X-Venttask-Version'))->toBe('build-42');
});

it('answers a throttled page and an unknown address with the app\'s own page, in the reader\'s language (M5 review)', function () {
    $this->withHeader('Accept-Language', 'de-DE,de;q=0.9')->get('/no-such-page-at-all')
        ->assertNotFound()->assertSee('<html lang="de"', false);

    $t = Api::team();
    $this->actingAs(Api::user($t['member']));
    for ($i = 0; $i < 5; $i++) {
        $this->get('/me/export')->assertOk();
    }
    $this->get('/me/export')->assertStatus(429)->assertInertia(fn ($p) => $p->component('Errors/Status')->where('status', 429));
});
