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
 * M3 DoD (spec 5.1): a guest reaches nothing that was not shared with them. A project visible to
 * the whole workspace — but not shared with the guest — is walked with the real ids of its
 * project, section, task, comment and file, on every workspace route that takes one: every answer
 * is 404. The lists a guest can read (projects, My Day, search, members) never contain it.
 */
it('answers 404 to a guest on every route for a workspace project not shared with them', function () {
    $storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $storage);
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['member2']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Open to members', 'template' => 'kanban'], Api::key())->json('data');
    $board = $this->getJson(Api::url($ws, "projects/{$project['id']}/tasks"))->json();
    $task = $board['data'][0]['id'];
    $comment = $this->postJson(Api::url($ws, "tasks/{$task}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Inside']]]]]], Api::key())->json('data.id');
    $file = $this->postJson(Api::url($ws, "tasks/{$task}/files"), ['name' => 'a.txt', 'mime' => 'text/plain', 'bytes' => 3], Api::key())->json('data.id');
    // M6.4 T5: a time entry on the task.
    $entry = $this->postJson(Api::url($ws, "tasks/{$task}/time-entries"), ['minutes' => 30], Api::key())->assertCreated()->json('data.id');
    $ids = ['project' => $project['id'], 'section' => $board['sections'][0]['id'], 'task' => $task, 'comment' => $comment, 'file' => $file, 'entry' => $entry];

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/w/{slug}') || str_starts_with($route->uri(), 'w/{slug}/'))
        ->filter(fn ($route) => preg_match('/\{(project|task|section|comment|file)\}/', $route->uri()) === 1);
    expect($routes->count())->toBeGreaterThanOrEqual(25);

    $this->actingAs(Api::user($t['guest']));
    $body = ['title' => 'x', 'name' => 'x', 'project_id' => $ids['project'], 'section_id' => $ids['section'], 'parent_id' => $ids['task'], 'emoji' => '👍'];
    foreach ($routes as $route) {
        $uri = preg_replace_callback('/\{(slug|project|task|section|comment|file|emoji|entry)\}/', fn ($m) => match ($m[1]) {
            'slug' => $ws['slug'], 'emoji' => '👍', default => $ids[$m[1]],
        }, $route->uri());
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $this->json($method, '/'.$uri, $body, ['If-Match' => '"1"', 'Idempotency-Key' => (string) Str::uuid()])
                ->assertStatus(404, "{$method} /{$uri} as guest");
        }
    }

    // The lists a guest reads never mention it.
    expect(json_encode($this->getJson(Api::url($ws, 'projects'))->assertOk()->json()))->not->toContain($project['id'])
        ->and(json_encode($this->getJson('/api/v1/me/day')->assertOk()->json()))->not->toContain($task)
        ->and(json_encode($this->getJson('/api/v1/me/inbox')->assertOk()->json()))->not->toContain($task);
    $this->getJson(Api::url($ws, 'members/overview'))->assertForbidden();
    expect(collect($this->getJson(Api::url($ws, 'members'))->assertOk()->json('data'))->pluck('sub')->all())->toBe([$t['guest']]);
});

/*
 * M3 review: the ids introduced in M3 — field, label, invitation, member — are walked from another
 * workspace by its owner, with an empty body. Every answer is 404: never 422 (validation ran
 * first), never 403 (the thing exists).
 */
it('answers 404 on every field, label, invitation, member and import route for another workspace\'s ids', function () {
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Launch'], Api::key())->json('data');
    $ids = [
        'project' => $project['id'],
        'task' => $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Hero', 'project_id' => $project['id']], Api::key())->json('data.id'),
        'field' => $this->postJson(Api::url($ws, "projects/{$project['id']}/fields"), ['name' => 'Budget', 'type' => 'number'], Api::key())->assertCreated()->json('data.id'),
        'label' => $this->postJson(Api::url($ws, 'labels'), ['name' => 'Copy', 'color' => 'mail'], Api::key())->assertCreated()->json('data.id'),
        'invitation' => $this->postJson(Api::url($ws, 'invitations'), ['emails' => ['walker@example.test'], 'role' => 'member'], Api::key())->assertCreated()->json('data.invited.0.id'),
        'sub' => $t['member'],
        'run' => $run = $this->postJson(Api::url($ws, 'imports'), [], Api::key())->assertCreated()->json('data.id'),
        'file' => $this->postJson(Api::url($ws, "imports/{$run}/files"), ['name' => 'a.csv', 'bytes' => 10], Api::key())->assertCreated()->json('data.id'),
        'export' => $this->postJson(Api::url($ws, 'exports'), [], Api::key())->assertStatus(202)->json('data.id'),
        // M6.3 N6: a status update.
        'update' => $this->postJson(Api::url($ws, "projects/{$project['id']}/status-updates"), ['status' => 'on_track', 'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]]], Api::key())->assertCreated()->json('data.id'),
    ];

    // M6.4 T5: a time entry (on its task: the walker fills both).
    $ids['entry'] = $this->postJson(Api::url($ws, "tasks/{$ids['task']}/time-entries"), ['minutes' => 5], Api::key())->assertCreated()->json('data.id');
    // M6.6 E1, E2: a post, its reply, a page and one of its versions.
    $words = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Inside']]]]];
    $ids['post'] = $this->postJson(Api::url($ws, "projects/{$project['id']}/posts"), ['body' => $words], Api::key())->assertCreated()->json('data.id');
    $ids['reply'] = $this->postJson(Api::url($ws, "posts/{$ids['post']}/replies"), ['body' => $words], Api::key())->assertCreated()->json('data.id');
    $ids['doc'] = $this->postJson(Api::url($ws, "projects/{$project['id']}/docs"), ['title' => 'Page'], Api::key())->assertCreated()->json('data.id');
    $ids['version'] = $this->getJson(Api::url($ws, "docs/{$ids['doc']}/versions"))->assertOk()->json('data.0.id');
    // M6.6 E3, E4: a form, and a pin on a task file (its id is the file walked here too).
    $ids['form'] = $this->postJson(Api::url($ws, "projects/{$project['id']}/forms"), ['name' => 'Intake'], Api::key())->assertCreated()->json('data.id');
    app()->instance(FileStorage::class, new FakeFileStorage);
    $image = $this->postJson(Api::url($ws, "tasks/{$ids['task']}/files"), ['name' => 'hero.png', 'mime' => 'image/png', 'bytes' => 10], Api::key())->assertCreated()->json('data.id');
    $ids['pin'] = (string) Str::ulid();
    Api::inScope($ws, $t['owner'], fn () => DB::table('file_pins')->insert(['id' => $ids['pin'], 'workspace_id' => $ws['id'], 'file_id' => $image, 'number' => 1, 'x' => 0.5, 'y' => 0.5, 'created_by' => $t['owner'], 'created_at' => now(), 'updated_at' => now()]));
    // M7.6: a personal API key.
    $ids['token'] = $this->postJson(Api::url($ws, 'api-tokens'), ['name' => 'Walker', 'scope' => 'read'], Api::key())->assertCreated()->json('data.id');

    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/w/{slug}') && preg_match('/\{(field|label|invitation|sub|run|export|update|entry|post|reply|doc|version|form|pin|token)\}/', $route->uri()) === 1);
    expect($routes->count())->toBeGreaterThanOrEqual(40);

    $other = Api::team('Beta');
    $this->actingAs(Api::user($other['owner']));
    $wrong = [];
    foreach ($routes as $route) {
        $uri = preg_replace_callback('/\{(\w+)\}/', fn ($m) => $m[1] === 'slug' ? $other['ws']['slug'] : $ids[$m[1]], $route->uri());
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $status = $this->json($method, '/'.$uri, [], ['Idempotency-Key' => (string) Str::uuid()])->status();
            if ($status !== 404) {
                $wrong[] = "{$method} ".$route->uri()." → {$status}";
            }
        }
    }
    expect($wrong)->toBe([]);
});

/*
 * M7.6 (ADR-0020): a guest holds no API key. A member's key dies the moment its owner becomes a guest:
 * every key-reachable route answers 401, and the key stays revoked.
 */
it('answers 401 on every key route once the key\'s owner is a guest', function () {
    config(['venttask.api.failures_per_minute' => 1000]); // every refusal below counts against the client's limit
    $t = Api::team();
    $ws = $t['ws'];
    $this->actingAs(Api::user($t['member']));
    $token = $this->postJson(Api::url($ws, 'api-tokens'), ['name' => 'Walker', 'scope' => 'write'], Api::key())->assertCreated()->json('token');
    $this->actingAs(Api::user($t['owner']))->patchJson(Api::url($ws, "members/{$t['member']}"), ['role' => 'guest'])->assertOk();

    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('api.token', $route->gatherMiddleware(), true));
    expect($routes->count())->toBeGreaterThanOrEqual(20);
    foreach ($routes as $route) {
        $uri = preg_replace('/\{(?!slug)[^}]+\}/', '01JAAAAAAAAAAAAAAAAAAAAAAA', str_replace('{slug}', $ws['slug'], $route->uri()));
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $this->json($method, '/'.$uri, ['title' => 'x'], ['Authorization' => 'Bearer '.$token, 'If-Match' => '"1"', 'Idempotency-Key' => (string) Str::uuid()])
                ->assertStatus(401, "{$method} /{$uri} with a guest's key");
        }
    }
    expect(Api::inScope($ws, $t['owner'], fn () => DB::table('api_tokens')->whereNull('revoked_at')->count()))->toBe(0);
});
