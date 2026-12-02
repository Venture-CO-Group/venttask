<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.4 (Figma 167:26614 + Dev notes 1–5): the Table view. Its rows come from the board's query
 * (`?view=table` adds the logged time, one query for the page — no N+1); its layout (columns, widths,
 * then-by sort levels) is kept in view_preferences and in a table saved view (closed shape).
 */

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Table', 'template' => 'kanban'], Api::key())->assertCreated()->json('data');
    $this->section = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections.0.id');
});

function tableTask(object $test, string $title, array $extra = []): array
{
    return $test->postJson(Api::url($test->ws, 'tasks'), ['title' => $title, 'project_id' => $test->project['id'], 'section_id' => $test->section, ...$extra], Api::key())->assertCreated()->json('data');
}

function tableUrl(object $test, string $query = '?view=table'): string
{
    return Api::url($test->ws, "projects/{$test->project['id']}/tasks{$query}");
}

it('opens the Table tab on its own URL', function () {
    $this->get("/w/{$this->ws['slug']}/p/{$this->project['id']}/table")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Project/Show')->where('view', 'table'));
});

it('adds the estimate and the logged minutes to every row of the table read', function () {
    $a = tableTask($this, 'Estimate me');
    $b = tableTask($this, 'Nothing logged');
    $this->patchJson(Api::url($this->ws, "tasks/{$a['id']}"), ['estimate_minutes' => 120], Api::ifMatch($a['version']))->assertOk();
    $this->postJson(Api::url($this->ws, "tasks/{$a['id']}/time-entries"), ['minutes' => 30], Api::key())->assertCreated();
    $this->postJson(Api::url($this->ws, "tasks/{$a['id']}/time-entries"), ['minutes' => 45], Api::key())->assertCreated();

    $rows = collect($this->getJson(tableUrl($this))->assertOk()->json('data'))->keyBy('id');
    expect($rows[$a['id']]['estimate_minutes'])->toBe(120)
        ->and($rows[$a['id']]['logged_minutes'])->toBe(75)
        ->and($rows[$b['id']]['logged_minutes'])->toBe(0);

    // The list and the board read stays as it was: no logged time unless the table asks.
    expect($this->getJson(tableUrl($this, ''))->json('data.0'))->not->toHaveKey('logged_minutes');
});

it('rejects an unknown view on the task read', function () {
    $this->getJson(tableUrl($this, '?view=spreadsheet'))->assertUnprocessable()->assertJsonValidationErrors('view');
});

it('reads the table with a constant number of queries, however many tasks (no N+1)', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(tableUrl($this))->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $first = tableTask($this, 'One');
    $this->postJson(Api::url($this->ws, "tasks/{$first['id']}/time-entries"), ['minutes' => 5], Api::key())->assertCreated();
    $small = $count();

    for ($i = 0; $i < 25; $i++) {
        $task = tableTask($this, "Task {$i}", ['assignee_sub' => $this->t['member']]);
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/time-entries"), ['minutes' => 10], Api::key())->assertCreated();
    }

    expect($count())->toBe($small);
});

it('never shows a private project’s rows to someone outside it (rule 2: 404)', function () {
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->assertCreated()->json('data');
    $this->actingAs(Api::user($this->t['member2']));

    $this->getJson(Api::url($this->ws, "projects/{$secret['id']}/tasks?view=table"))->assertNotFound();
    $this->get("/w/{$this->ws['slug']}/p/{$secret['id']}/table")->assertNotFound();
});

describe('the table layout in view_preferences', function () {
    it('keeps the columns, their widths and the then-by sort levels per person', function () {
        $field = (string) Str::ulid();
        $prefs = [
            'sort' => ['field' => 'priority', 'dir' => 'desc'],
            'table_sort' => [['field' => 'estimate', 'dir' => 'desc'], ['field' => 'due', 'dir' => 'asc'], ['field' => "field:{$field}", 'dir' => 'desc']],
            'columns' => ['title', 'assignees', 'logged', "field:{$field}", 'completed'],
            'widths' => ['title' => 320, "field:{$field}" => 140],
        ];
        $url = Api::url($this->ws, "projects/{$this->project['id']}/view-preferences");
        $this->putJson($url, $prefs)->assertOk();

        expect($this->getJson($url)->json('data'))->toMatchArray($prefs);
        // The layout lives in its own column, beside the 4 KB preferences.
        $row = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('view_preferences')->where('project_id', $this->project['id'])->first());
        expect(json_decode((string) $row->table, true))->toEqual(['columns' => $prefs['columns'], 'widths' => $prefs['widths'], 'table_sort' => $prefs['table_sort']]);
    });

    it('fits the largest valid layout under its column’s check (422 at the limit, never a CHECK 500)', function () {
        $columns = array_map(fn (): string => 'field:'.Str::ulid(), range(1, 60));
        $prefs = ['columns' => $columns, 'widths' => array_fill_keys($columns, 640)];
        $this->putJson(Api::url($this->ws, "projects/{$this->project['id']}/view-preferences"), $prefs)->assertOk();
    });

    it('validates the closed layout shape', function (array $prefs, string $field) {
        $this->putJson(Api::url($this->ws, "projects/{$this->project['id']}/view-preferences"), $prefs)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'unknown column' => [['columns' => ['drop table']], 'columns.0'],
        'duplicate column' => [['columns' => ['title', 'title']], 'columns.0'],
        'keyed columns' => [['columns' => ['a' => 'title']], 'columns'],
        'too many columns' => [['columns' => array_map(fn (int $i): string => 'field:'.Str::ulid(), range(1, 61))], 'columns'],
        'too narrow' => [['widths' => ['title' => 10]], 'widths.title'],
        'too wide' => [['widths' => ['title' => 5000]], 'widths.title'],
        'bad width key' => [['widths' => ['<script>' => 100]], 'widths'],
        'four sort levels' => [['table_sort' => [['field' => 'due', 'dir' => 'asc'], ['field' => 'title', 'dir' => 'asc'], ['field' => 'priority', 'dir' => 'asc'], ['field' => 'start', 'dir' => 'asc']]], 'table_sort'],
        'bad table sort field' => [['table_sort' => [['field' => 'password', 'dir' => 'asc']]], 'table_sort.0.field'],
        'a level twice' => [['table_sort' => [['field' => 'due', 'dir' => 'asc'], ['field' => 'due', 'dir' => 'desc']]], 'table_sort.0.field'],
        // The list's sort stays the list's: a table-only field never reaches it (review).
        'table field in the list sort' => [['sort' => ['field' => 'logged', 'dir' => 'asc']], 'sort.field'],
    ]);
});

describe('a table saved view', function () {
    it('saves the table type with its columns, widths and sort levels (closed shape)', function () {
        $config = [
            'table_sort' => [['field' => 'logged', 'dir' => 'desc'], ['field' => 'title', 'dir' => 'asc']],
            'group' => 'priority',
            'columns' => ['title', 'due', 'start', 'logged'],
            'widths' => ['due' => 160],
        ];
        $view = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/saved-views"), ['name' => 'Time', 'view_type' => 'table', 'config' => $config, 'shared' => false], Api::key())
            ->assertCreated()->json('data');
        expect($view['view_type'])->toBe('table')->and($view['config'])->toMatchArray($config);

        $this->patchJson(Api::url($this->ws, "saved-views/{$view['id']}"), ['config' => [...$config, 'columns' => ['title', 'priority']]], Api::ifMatch($view['version']))
            ->assertOk()->assertJsonPath('data.config.columns', ['title', 'priority']);
    });

    it('refuses the table-only settings on another view type', function (string $key, mixed $value) {
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/saved-views"), ['name' => 'List', 'view_type' => 'list', 'config' => [$key => $value], 'shared' => false], Api::key())
            ->assertUnprocessable()->assertJsonValidationErrors("config.{$key}");

        $list = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/saved-views"), ['name' => 'List', 'view_type' => 'list', 'config' => [], 'shared' => false], Api::key())->assertCreated()->json('data');
        $this->patchJson(Api::url($this->ws, "saved-views/{$list['id']}"), ['config' => [$key => $value]], Api::ifMatch($list['version']))
            ->assertUnprocessable()->assertJsonValidationErrors("config.{$key}");
        // Turned into a table in the same write, it may.
        $this->patchJson(Api::url($this->ws, "saved-views/{$list['id']}"), ['view_type' => 'table', 'config' => [$key => $value]], Api::ifMatch($list['version']))->assertOk();
    })->with([
        'columns' => ['columns', ['title']],
        'widths' => ['widths', ['title' => 200]],
        'table sort' => ['table_sort', [['field' => 'due', 'dir' => 'asc']]],
    ]);
});
