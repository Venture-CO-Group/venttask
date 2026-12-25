<?php

declare(strict_types=1);

/*
 * The public release-notes feed ventHub reads every hour (ventHub docs/integrations/changelog-feed.md):
 * GET /changelog.json → {entries: [{id, version?, title, body?, kind, published_at, url?}]}, newest first.
 * Public product content: no sign-in, no workspace, no session, no cookie — and never a redirect
 * (ventHub does not follow one). The entries come from resources/data/changelog.json.
 */

use Tests\Support\Api;

it('serves the release notes to anyone, as cacheable JSON, without a redirect', function () {
    $response = $this->get('/changelog.json')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/json')
        ->and($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=3600')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->json())->toHaveKey('entries')
        ->and($response->json('entries'))->toBeArray()
        ->and(array_is_list($response->json('entries')))->toBeTrue();

    // A JSON client (ventHub sends Accept: application/json) gets the same answer.
    $this->getJson('/changelog.json')->assertOk()->assertExactJson($response->json());
});

it('carries nothing personal, even when signed in', function () {
    $t = Api::team('Secret Workspace');
    $this->actingAs(Api::user($t['owner']));

    $response = $this->get('/changelog.json')->assertOk();

    expect($response->getContent())->not->toContain('Secret Workspace')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('public');
});

it('serves exactly the entries of the data file', function () {
    $file = json_decode((string) file_get_contents(resource_path('data/changelog.json')), true, 8, JSON_THROW_ON_ERROR);

    $this->get('/changelog.json')->assertOk()->assertExactJson(['entries' => $file['entries']]);
});

it('keeps every entry of the data file within ventHub\'s contract', function () {
    $file = json_decode((string) file_get_contents(resource_path('data/changelog.json')), true, 8, JSON_THROW_ON_ERROR);

    expect(array_keys($file))->toBe(['entries'])
        ->and(array_is_list($file['entries']))->toBeTrue();

    $ids = [];
    $previous = null;
    foreach ($file['entries'] as $i => $e) {
        expect(array_diff(array_keys($e), ['id', 'version', 'title', 'body', 'kind', 'published_at', 'url']))->toBe([], "entry {$i}: unknown field")
            ->and($e['id'] ?? null)->toBeString()->toMatch('/^[A-Za-z0-9._:-]{1,64}$/')
            ->and($e['title'] ?? null)->toBeString()->not->toBeEmpty()
            ->and(mb_strlen($e['title']))->toBeLessThanOrEqual(200)
            ->and($e['title'])->toBe(strip_tags($e['title']))
            ->and($e['kind'] ?? null)->toBeIn(['feature', 'improvement', 'fix'])
            ->and($e['published_at'] ?? null)->toBeString()->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
        if (array_key_exists('version', $e)) {
            expect($e['version'])->toBeString()->and(mb_strlen($e['version']))->toBeLessThanOrEqual(32);
        }
        if (array_key_exists('body', $e)) {
            expect($e['body'])->toBeString()->toBe(strip_tags($e['body']))
                ->and(mb_strlen($e['body']))->toBeLessThanOrEqual(4000);
        }
        if (array_key_exists('url', $e)) {
            // Only a link on ventTask's own host survives on ventHub's side.
            expect($e['url'])->toBeString()->toStartWith('https://task.ventureco.app/')->not->toMatch('/[\s\\\\@]/');
        }
        expect($ids)->not->toContain($e['id']);
        $ids[] = $e['id'];

        $at = strtotime($e['published_at']);
        if ($previous !== null) {
            expect($at)->toBeLessThanOrEqual($previous, "entry {$i}: newest first");
        }
        $previous = $at;
    }
});
