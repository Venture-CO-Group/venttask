<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Platform\Domain\FractionalIndex;
use App\Modules\Search\Domain\Contracts\SearchIndex;
use App\Modules\Tasks\Application\Actions\TaskAssignees;
use App\Modules\Tasks\Application\Queries\Dashboard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meilisearch\Client;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M5.6 — the server-side budgets of spec 19, measured on every CI run (p95 of 20 warm requests).
 * The board (500 tasks, ≤ 600 ms) is BoardPerformanceTest; the 10 000-task import is
 * ImportPerformanceTest. Client-side ones (LCP, 60 fps, realtime delivery) run in Playwright.
 */

/** p95 in milliseconds of $runs calls, after one warm-up call. */
function p95Of(Closure $call, int $runs = 20): float
{
    $call();
    $timings = [];
    for ($i = 0; $i < $runs; $i++) {
        $start = hrtime(true);
        $call();
        $timings[] = (hrtime(true) - $start) / 1e6;
    }
    sort($timings);

    return $timings[(int) ceil(0.95 * count($timings)) - 1];
}

/** $count of my tasks with due dates spread over overdue, today, the week and later, in one project. */
function seedMyTasks(array $ws, string $sub, string $projectId, int $count): void
{
    Api::inScope($ws, $sub, function () use ($ws, $sub, $projectId, $count): void {
        $section = DB::table('sections')->where('project_id', $projectId)->value('id');
        $position = null;
        $tasks = $links = [];
        for ($i = 0; $i < $count; $i++) {
            $position = FractionalIndex::between($position, null);
            $id = (string) Str::ulid();
            $tasks[] = ['id' => $id, 'workspace_id' => $ws['id'], 'root_id' => $id, 'parent_id' => null, 'title' => "Mine {$i}", 'position' => $position, 'created_by' => $sub, 'assignee_sub' => $sub, 'due_on' => now()->addDays(($i % 40) - 10)->toDateString(), 'created_at' => now(), 'updated_at' => now()];
            $links[] = ['id' => (string) Str::ulid(), 'workspace_id' => $ws['id'], 'project_id' => $projectId, 'task_id' => $id, 'section_id' => $section, 'position' => $position, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($tasks, 500) as $chunk) {
            DB::table('tasks')->insert($chunk);
        }
        foreach (array_chunk($links, 500) as $chunk) {
            DB::table('project_tasks')->insert($chunk);
        }
        // M7.2a (ADR-0027): the assignee list mirrors assignee_sub (as the backfill writes it).
        app(TaskAssignees::class)->seed($ws['id'], array_fill_keys(array_column($tasks, 'id'), [$sub]));
    });
}

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Budget', 'template' => 'kanban'], Api::key())->assertCreated()->json('data');
});

it('opens My Day with 300 of my tasks in p95 ≤ 400 ms (server)', function () {
    seedMyTasks($this->ws, $this->t['member'], $this->project['id'], 300);
    $this->getJson('/api/v1/me/day')->assertOk();

    expect(p95Of(fn () => $this->getJson('/api/v1/me/day')->assertOk()))->toBeLessThanOrEqual(400.0);
})->group('performance');

it('creates a task in p95 ≤ 150 ms', function () {
    $url = Api::url($this->ws, 'tasks');
    $body = ['title' => 'Quick one', 'project_id' => $this->project['id']];

    expect(p95Of(fn () => $this->postJson($url, $body, Api::key())->assertCreated()))->toBeLessThanOrEqual(150.0);
})->group('performance');

it('answers a search in p95 ≤ 100 ms', function () {
    $prefix = 'test_'.Str::lower(Str::random(10)).'_';
    config(['scout.driver' => 'meilisearch', 'venttask.search.prefix' => $prefix]);
    app()->forgetInstance(SearchIndex::class);
    app(SearchIndex::class)->configure();
    try {
        seedMyTasks($this->ws, $this->t['member'], $this->project['id'], 10);
        for ($i = 0; $i < 60; $i++) {
            $this->postJson(Api::url($this->ws, 'tasks'), ['title' => "Offer letter {$i} for Redrent", 'project_id' => $this->project['id']], Api::key())->assertCreated();
        }
        app(DrainOutbox::class)->handle(500);
        app(SearchIndex::class)->waitForAll();

        $url = '/api/v1/search?'.http_build_query(['q' => 'redrent offer', 'workspace' => 'all']);
        expect($this->getJson($url)->assertOk()->json('data.tasks'))->not->toBeEmpty();
        expect(p95Of(fn () => $this->getJson($url)->assertOk()))->toBeLessThanOrEqual(100.0);
    } finally {
        $client = new Client((string) config('scout.meilisearch.host'), (string) config('scout.meilisearch.key'));
        foreach ([SearchIndex::TASKS, SearchIndex::PROJECTS, SearchIndex::DOCS] as $index) {
            $client->deleteIndex($prefix.$index);
        }
    }
})->group('performance');

it('lists the Inbox in p95 ≤ 300 ms', function () {
    $this->getJson('/api/v1/me/inbox')->assertOk();

    expect(p95Of(fn () => $this->getJson('/api/v1/me/inbox')->assertOk()))->toBeLessThanOrEqual(300.0);
})->group('performance');

it('draws the Workload of 500 tasks in p95 ≤ 400 ms', function () {
    seedMyTasks($this->ws, $this->t['member'], $this->project['id'], 500);
    $url = Api::url($this->ws, 'workload?weeks=12');
    expect(collect($this->getJson($url)->assertOk()->json('data.tasks'))->count())->toBeGreaterThan(100);

    expect(p95Of(fn () => $this->getJson($url)->assertOk()))->toBeLessThanOrEqual(400.0);
    expect(p95Of(fn () => $this->getJson($url.'&project='.$this->project['id'])->assertOk()))->toBeLessThanOrEqual(400.0);
})->group('performance');

it('computes the Dashboard of 500 tasks in p95 ≤ 400 ms, uncached', function () {
    seedMyTasks($this->ws, $this->t['member'], $this->project['id'], 500);
    $dashboard = app(Dashboard::class);
    $url = Api::url($this->ws, 'dashboard?project='.$this->project['id']);
    expect($this->getJson($url)->assertOk()->json('data.kpi.total'))->toBeGreaterThanOrEqual(500);

    // A new generation each time: every call computes, none is served from the cache.
    expect(p95Of(function () use ($dashboard, $url) {
        $dashboard->invalidate($this->ws['id']);
        $this->getJson($url)->assertOk();
    }))->toBeLessThanOrEqual(400.0);
    expect(p95Of(function () use ($dashboard) {
        $dashboard->invalidate($this->ws['id']);
        $this->getJson(Api::url($this->ws, 'dashboard'))->assertOk();
    }))->toBeLessThanOrEqual(400.0);
})->group('performance');

it('applies a 200-task project template (sections, subtasks, dates, labels, fields, descriptions) in p95 ≤ 400 ms (M6.5)', function () {
    $node = fn (int $i, array $subtasks = []): array => [
        'title' => "Task {$i}", 'type' => $i % 10 === 0 ? 'milestone' : 'task', 'priority' => 'medium', 'start' => $i % 30, 'due' => $i % 30 + 2,
        'description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "Step {$i}: check the brief and the budget."]]]]],
        'labels' => ['Copy', 'Design'], 'values' => [['field' => 'f1', 'options' => ['Web']], ['field' => 'f2', 'number' => $i]], 'subtasks' => $subtasks,
    ];
    $sections = [];
    for ($s = 0; $s < 4; $s++) {
        $tasks = [];
        for ($r = 0; $r < 10; $r++) {
            $base = ($s * 10 + $r) * 5;
            $tasks[] = $node($base, array_map(fn (int $k): array => $node($base + $k), [1, 2, 3, 4]));
        }
        $sections[] = ['name' => "Phase {$s}", 'tasks' => $tasks];
    }
    $payload = ['v' => 1, 'labels' => [['name' => 'Copy', 'color' => 'sign'], ['name' => 'Design', 'color' => 'mail']],
        'fields' => [['ref' => 'f1', 'name' => 'Channel', 'type' => 'select', 'options' => [['name' => 'Web', 'color' => 'mail']]], ['ref' => 'f2', 'name' => 'Points', 'type' => 'number']],
        'sections' => $sections, 'loose' => []];
    $id = (string) Str::ulid();
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_templates')->insert([
        'id' => $id, 'workspace_id' => $this->ws['id'], 'kind' => 'project', 'scope' => 'workspace', 'owner_sub' => $this->t['owner'], 'name' => 'Big', 'version' => 1,
        'payload' => json_encode($payload), 'preview' => '{"sections":[],"tasks":[]}', 'task_count' => 40, 'subtask_count' => 160, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $url = Api::url($this->ws, 'projects/from-template');
    $created = $this->postJson($url, ['template' => $id], Api::key())->assertCreated()->json('data.id');
    expect(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('tasks')->where('root_id', '!=', '')->whereIn('root_id', DB::table('project_tasks')->where('project_id', $created)->select('task_id'))->count()))->toBe(200);

    expect(p95Of(fn () => $this->postJson($url, ['template' => $id], Api::key())->assertCreated(), 10))->toBeLessThanOrEqual(400.0);
})->group('performance');
