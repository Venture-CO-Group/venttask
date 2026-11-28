<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\FractionalIndex;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/** Seeds $count tasks (each with 2 subtasks, one done) over the project's sections, in the scope. */
function seedBoard(array $ws, string $sub, string $projectId, int $count): void
{
    Api::inScope($ws, $sub, function () use ($ws, $sub, $projectId, $count): void {
        $sections = DB::table('sections')->where('project_id', $projectId)->pluck('id')->all();
        $position = null;
        $tasks = $links = [];
        for ($i = 0; $i < $count; $i++) {
            $position = FractionalIndex::between($position, null);
            $id = (string) Str::ulid();
            $tasks[] = ['id' => $id, 'workspace_id' => $ws['id'], 'root_id' => $id, 'parent_id' => null, 'title' => "Task {$i}", 'position' => $position, 'created_by' => $sub, 'completed_at' => null, 'created_at' => now(), 'updated_at' => now()];
            foreach ([0, 1] as $n) {
                $sid = (string) Str::ulid();
                $tasks[] = ['id' => $sid, 'workspace_id' => $ws['id'], 'root_id' => $id, 'parent_id' => $id, 'title' => "Sub {$n}", 'position' => FractionalIndex::between(null, null), 'created_by' => $sub, 'completed_at' => $n === 0 ? now() : null, 'created_at' => now(), 'updated_at' => now()];
            }
            $links[] = ['id' => (string) Str::ulid(), 'workspace_id' => $ws['id'], 'project_id' => $projectId, 'task_id' => $id, 'section_id' => $sections[$i % count($sections)], 'position' => $position, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($tasks, 500) as $chunk) {
            DB::table('tasks')->insert($chunk);
        }
        foreach (array_chunk($links, 500) as $chunk) {
            DB::table('project_tasks')->insert($chunk);
        }
    });
}

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
});

it('serves a board of 500 tasks with p95 ≤ 600 ms (benchmark, spec 19)', function () {
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Big'], Api::key())->json('data');
    foreach (['Incoming', 'Planning', 'Production', 'Approval', 'Done'] as $name) {
        $this->postJson(Api::url($this->ws, "projects/{$project['id']}/sections"), ['name' => $name], Api::key())->assertCreated();
    }
    seedBoard($this->ws, $this->t['member'], $project['id'], 500);
    $url = Api::url($this->ws, "projects/{$project['id']}/tasks");
    $this->getJson($url)->assertOk()->assertJsonCount(500, 'data')->assertJsonPath('next_cursor', null);

    $timings = [];
    for ($i = 0; $i < 20; $i++) {
        $start = hrtime(true);
        $this->getJson($url)->assertOk();
        $timings[] = (hrtime(true) - $start) / 1e6;
    }
    sort($timings);
    $p95 = $timings[(int) ceil(0.95 * count($timings)) - 1];

    expect($p95)->toBeLessThanOrEqual(600.0);
})->group('performance');

it('reads a board with a constant number of queries, however many tasks (no N+1)', function () {
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Count', 'template' => 'kanban'], Api::key())->json('data');
    $url = Api::url($this->ws, "projects/{$project['id']}/tasks");

    $count = function () use ($url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };

    $small = $count();
    seedBoard($this->ws, $this->t['member'], $project['id'], 120);
    expect($count())->toBe($small);
});

it('pages a large board with a cursor and loses no task', function () {
    $project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Paged'], Api::key())->json('data');
    $this->postJson(Api::url($this->ws, "projects/{$project['id']}/sections"), ['name' => 'Only'], Api::key())->assertCreated();
    seedBoard($this->ws, $this->t['member'], $project['id'], 1100);

    $seen = [];
    $cursor = null;
    do {
        $page = $this->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks").($cursor ? "?cursor={$cursor}" : ''))->assertOk()->json();
        $seen = [...$seen, ...array_column($page['data'], 'id')];
        $cursor = $page['next_cursor'];
    } while ($cursor !== null);

    expect(count($seen))->toBe(1100)->and(count(array_unique($seen)))->toBe(1100);
});
