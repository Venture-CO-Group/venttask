<?php

declare(strict_types=1);

/*
 * M5.4: ventTask installs as an app. The manifest names it and its icons, the service worker keeps
 * only the build's own files and one offline page — never an API answer, never a page with data.
 */

use Tests\Support\Api;

it('serves an offline page to anyone, in the reader\'s language, without data', function () {
    $this->get('/offline/hu')
        ->assertOk()
        ->assertInertia(fn ($p) => $p->component('Errors/Status')->where('status', 0)->where('reference', null)->where('locale', 'hu'));
    $this->withHeader('Accept-Language', 'de-DE,de;q=0.9')->get('/offline')
        ->assertOk()->assertInertia(fn ($p) => $p->where('locale', 'de'));
    $this->get('/offline/xx')->assertNotFound();
});

it('keeps the cached offline page free of anything personal, even when signed in (M5.6 security S2)', function () {
    $t = Api::team('Secret Workspace');
    $this->actingAs(Api::user($t['owner']));

    $response = $this->get('/offline/en')->assertOk();

    // No shared props (name, workspaces, invitations, unread), no session, no cookie.
    $response->assertInertia(fn ($p) => $p->missing('shell')->missing('preferences'));
    expect($response->getContent())->not->toContain('Secret Workspace')
        ->and($response->headers->getCookies())->toBe([]);
});

it('describes an installable app whose icons exist', function () {
    $manifest = json_decode((string) file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest)->toMatchArray(['name' => 'ventTask', 'short_name' => 'ventTask', 'start_url' => '/', 'scope' => '/', 'display' => 'standalone'])
        ->and($manifest['theme_color'])->toMatch('/^#[0-9a-f]{6}$/')
        ->and($manifest['background_color'])->toMatch('/^#[0-9a-f]{6}$/');

    $sizes = collect($manifest['icons'])->map(fn ($i) => $i['sizes'].' '.($i['purpose'] ?? 'any'))->all();
    expect($sizes)->toContain('192x192 any', '512x512 any', '512x512 maskable');
    foreach ($manifest['icons'] as $icon) {
        $file = public_path(ltrim($icon['src'], '/'));
        expect($file)->toBeFile();
        [$w, $h] = getimagesize($file) ?: [0, 0];
        expect("{$w}x{$h}")->toBe($icon['sizes']);
    }
});

it('links the manifest from every page', function () {
    $html = $this->get('/offline/en')->getContent();

    expect($html)->toContain('rel="manifest" href="/manifest.webmanifest"')
        ->toContain('name="theme-color"')
        ->toContain('rel="apple-touch-icon"');
});

it('keeps the service worker away from API answers and pages with data', function () {
    $sw = (string) file_get_contents(public_path('sw.js'));

    // Only the hashed build files are cached; navigations go to the network and fall back to /offline.
    expect($sw)->toContain("'/build/'")
        ->toContain("'/offline'")
        // M6.7 E5: the one API the worker calls is the push lines, fetched with no-store and never put in a cache.
        ->and(str_replace("'/api/v1/me/push/lines'", '', $sw))->not->toContain('/api/v1')
        ->and($sw)->toContain("fetch(PUSH_LINES, { credentials: 'same-origin', cache: 'no-store'")
        ->and(substr_count($sw, 'cache.put('))->toBe(2); // the build files and the offline page only
});
