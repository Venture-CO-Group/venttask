<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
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

/*
 * M6.6 E3, E4: a private project's forms and the pins on its images — every route with a form,
 * file or pin id answers 404 to a member and a guest who were not added (rule 2).
 */
it('answers 404 on every form, file-pin and pin route of a private project to an outsider', function () {
    app()->instance(FileStorage::class, new FakeFileStorage);
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['member2']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $task = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Hero', 'project_id' => $project['id']], Api::key())->json('data.id');
    $ids = [
        'project' => $project['id'],
        'form' => $this->postJson(Api::url($ws, "projects/{$project['id']}/forms"), ['name' => 'Intake'], Api::key())->assertCreated()->json('data.id'),
        'file' => $this->postJson(Api::url($ws, "tasks/{$task}/files"), ['name' => 'hero.png', 'mime' => 'image/png', 'bytes' => 10], Api::key())->assertCreated()->json('data.id'),
        'pin' => (string) Str::ulid(),
    ];
    Api::inScope($ws, $t['member2'], fn () => DB::table('file_pins')->insert(['id' => $ids['pin'], 'workspace_id' => $ws['id'], 'file_id' => $ids['file'], 'number' => 1, 'x' => 0.5, 'y' => 0.5, 'created_by' => $t['member2'], 'created_at' => now(), 'updated_at' => now()]), 'member');

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/w/{slug}') && preg_match('/\{(form|pin)\}|\{project\}\/forms|\{file\}\/pins/', $route->uri()) === 1);
    expect($routes->count())->toBeGreaterThanOrEqual(12);

    $body = ['name' => 'x', 'x' => 0.5, 'y' => 0.5, 'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x']]]]]];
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

/*
 * M6.10 (extra 1): a file on a private project's post — every route with a {file} id answers 404
 * to a member and a guest who were not added, before and after the upload arrived (rule 2).
 */
it('answers 404 on every file route for a private project post\'s file to an outsider', function () {
    $storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $storage);
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['member2']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $words = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Inside']]]]];
    $post = $this->postJson(Api::url($ws, "projects/{$project['id']}/posts"), ['body' => $words], Api::key())->assertCreated()->json('data.id');
    $pending = $this->postJson(Api::url($ws, "posts/{$post}/files"), ['name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 10], Api::key())->assertCreated()->json('data.id');
    $done = $this->postJson(Api::url($ws, "posts/{$post}/files"), ['name' => 'hero.png', 'mime' => 'image/png', 'bytes' => 10], Api::key())->assertCreated()->json('data.id');
    $storage->arrive(Api::inScope($ws, $t['member2'], fn () => (string) DB::table('files')->where('id', $done)->value('storage_key'), 'member'), 'ten bytes!');
    $this->postJson(Api::url($ws, "files/{$done}/complete"))->assertOk();

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/w/{slug}') && preg_match('/\{file\}/', $route->uri()) === 1
            && preg_match_all('/\{(\w+)\}/', $route->uri()) === 2); // {slug} and {file} only (an import's files are not post files)
    expect($routes->count())->toBeGreaterThanOrEqual(5);

    foreach (['member', 'guest'] as $outsider) {
        $this->actingAs(Api::user($t[$outsider]));
        foreach ([$pending, $done] as $file) {
            foreach ($routes as $route) {
                $uri = preg_replace_callback('/\{(\w+)\}/', fn ($m) => $m[1] === 'slug' ? $ws['slug'] : $file, $route->uri());
                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $this->json($method, '/'.$uri, ['x' => 0.5, 'y' => 0.5], ['If-Match' => '"1"', 'Idempotency-Key' => (string) Str::uuid()])
                        ->assertStatus(404, "{$method} /{$uri} as {$outsider}");
                }
            }
        }
    }
});

/*
 * M7.6 (ADR-0020): a personal API key acts with its owner's live visibility. A member's read & write
 * key, on every key-reachable route with a private project's, section's or task's id: 404 — exactly
 * as their session would answer (rule 2).
 */
it('answers 404 to an outsider\'s API key on every key route for a private project, its section and its task', function () {
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['member2']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
    $board = $this->getJson(Api::url($ws, "projects/{$project['id']}/tasks"))->json();
    $ids = ['project' => $project['id'], 'section' => $board['sections'][0]['id'], 'task' => $board['data'][0]['id']];
    $this->actingAs(Api::user($t['member']));
    $token = $this->postJson(Api::url($ws, 'api-tokens'), ['name' => 'Walker', 'scope' => 'write'], Api::key())->assertCreated()->json('token');

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('api.token', $route->gatherMiddleware(), true))
        ->filter(fn ($route) => preg_match('/\{(project|task|section)\}/', $route->uri()) === 1);
    expect($routes->count())->toBeGreaterThanOrEqual(12);

    $body = ['title' => 'x', 'name' => 'x', 'project_id' => $ids['project'], 'section_id' => $ids['section'], 'parent_id' => $ids['task']];
    foreach ($routes as $route) {
        $uri = preg_replace_callback('/\{(slug|project|task|section)\}/', fn ($m) => $m[1] === 'slug' ? $ws['slug'] : $ids[$m[1]], $route->uri());
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $this->json($method, '/'.$uri, $body, ['Authorization' => 'Bearer '.$token, 'If-Match' => '"1"', 'Idempotency-Key' => (string) Str::uuid()])
                ->assertStatus(404, "{$method} /{$uri} with the member's key");
        }
    }
    // …and a task the member does see answers with the key.
    $mine = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Mine'], ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $this->getJson(Api::url($ws, "tasks/{$mine}"), ['Authorization' => 'Bearer '.$token])->assertOk();
});
