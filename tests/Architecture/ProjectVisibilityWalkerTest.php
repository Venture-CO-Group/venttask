<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class);

/*
 * ADR-0003 / CLAUDE.md rule 2: inside a workspace, a private project and its tasks exist only for
 * the entitled. Every /api/v1/w/{slug} route with a {project}, {task} or {section} parameter is
 * called with the real ids of a private project's resources, as a member and a guest who were
 * not added: each answer must be 404 (never 403, never 2xx, never 422 — that would confirm it).
 */
it('answers 404 on every route for a private project, its section and its task to an outsider', function () {
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['member2']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
    $board = $this->getJson(Api::url($ws, "projects/{$project['id']}/tasks"))->json();
    $ids = ['project' => $project['id'], 'section' => $board['sections'][0]['id'], 'task' => $board['data'][0]['id']];

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/w/{slug}') || str_starts_with($route->uri(), 'w/{slug}/'))
        ->filter(fn ($route) => preg_match('/\{(project|task|section)\}/', $route->uri()) === 1);
    expect($routes->count())->toBeGreaterThanOrEqual(15);

    $body = ['title' => 'x', 'name' => 'x', 'project_id' => $ids['project'], 'section_id' => $ids['section'], 'parent_id' => $ids['task']];
    foreach (['member', 'guest'] as $outsider) {
        $this->actingAs(Api::user($t[$outsider]));
        foreach ($routes as $route) {
            $uri = preg_replace_callback('/\{(slug|project|task|section)\}/', fn ($m) => $m[1] === 'slug' ? $ws['slug'] : $ids[$m[1]], $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->json($method, '/'.$uri, $body, ['If-Match' => '"1"', 'Idempotency-Key' => (string) Str::uuid()])
                    ->assertStatus(404, "{$method} /{$uri} as {$outsider}");
            }
        }
    }
});

/*
 * M6.6 E1, E2: a private project's posts, replies, pages and versions — every route with one of
 * those ids answers 404 to a member and a guest who were not added (rule 2).
 */
it('answers 404 on every post, reply, doc and version route of a private project to an outsider', function () {
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['member2']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $words = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Inside']]]]];
    $ids = ['post' => $this->postJson(Api::url($ws, "projects/{$project['id']}/posts"), ['body' => $words], Api::key())->assertCreated()->json('data.id')];
    $ids['reply'] = $this->postJson(Api::url($ws, "posts/{$ids['post']}/replies"), ['body' => $words], Api::key())->assertCreated()->json('data.id');
    $ids['doc'] = $this->postJson(Api::url($ws, "projects/{$project['id']}/docs"), ['title' => 'Plan'], Api::key())->assertCreated()->json('data.id');
    $ids['version'] = $this->getJson(Api::url($ws, "docs/{$ids['doc']}/versions"))->json('data.0.id');

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/w/{slug}') && preg_match('/\{(post|reply|doc|version)\}/', $route->uri()) === 1);
    expect($routes->count())->toBeGreaterThanOrEqual(16);

    $body = ['body' => $words, 'title' => 'x', 'parent_id' => null, 'position' => 0, 'emoji' => '👍'];
    foreach (['member', 'guest'] as $outsider) {
        $this->actingAs(Api::user($t[$outsider]));
        foreach ($routes as $route) {
            $uri = preg_replace_callback('/\{(\w+)\}/', fn ($m) => $m[1] === 'slug' ? $ws['slug'] : $ids[$m[1]], $route->uri());
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->json($method, '/'.$uri, $body, ['If-Match' => '"1"', 'Idempotency-Key' => (string) Str::uuid()])
                    ->assertStatus(404, "{$method} /{$uri} as {$outsider}");
            }
        }
    }
});
