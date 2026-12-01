<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.4 T5 — estimate and time tracking (spec 23.4, Figma 142:21718 + dev notes): the estimate with
 * If-Match; one running timer per person across workspaces (the conflict never says where); manual
 * entries; totals with subtasks; the author edits and deletes (Undo), the project admin reads all;
 * the CSV is formula-safe; days in the author's time zone; the Dashboard's time cards fill.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
    $this->task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Review homepage hero copy', 'project_id' => $this->project['id']], Api::key())->json('data');
    $this->sub = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Check DE / RU length', 'parent_id' => $this->task['id']], Api::key())->json('data');
    $this->other = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Approve pricing', 'project_id' => $this->project['id']], Api::key())->json('data');
    $this->actingAs(Api::user($this->t['member']));
});

function timeOf(object $test, string $taskId): array
{
    return $test->getJson(Api::url($test->ws, "tasks/{$taskId}/time"))->assertOk()->json('data');
}

function logTime(object $test, string $taskId, array $body): TestResponse
{
    return $test->postJson(Api::url($test->ws, "tasks/{$taskId}/time-entries"), $body, Api::key());
}

it('writes the estimate with If-Match and refuses a stale version with the current task', function () {
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['estimate_minutes' => 360], Api::ifMatch(1))
        ->assertOk()->assertJsonPath('data.estimate_minutes', 360)->assertJsonPath('data.version', 2);
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['estimate_minutes' => 90], Api::ifMatch(1))
        ->assertStatus(409)->assertJsonPath('code', 'version_conflict')->assertJsonPath('current.estimate_minutes', 360);
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['estimate_minutes' => -5], Api::ifMatch(2))->assertUnprocessable();
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['estimate_minutes' => null], Api::ifMatch(2))->assertOk()->assertJsonPath('data.estimate_minutes', null);
    expect(timeOf($this, $this->task['id'])['estimate_minutes'])->toBeNull();
    // The timeline says the estimate changed (set, then removed).
    $lines = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('activities')->where('task_id', $this->task['id'])->where('kind', 'updated')->orderBy('id')->pluck('data')->all());
    expect(array_map(fn ($d) => array_key_exists('estimate_minutes', json_decode((string) $d, true)['after'] ?? []) ? json_decode((string) $d, true)['after']['estimate_minutes'] : 'missing', $lines))->toBe([360, null]);
});

it('runs one timer per person: a start on another task here stops the first', function () {
    $first = $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertCreated()->json('data');
    expect($first['running'])->toBeTrue()->and($first['minutes'])->toBeNull()->and($first['spent_on'])->toBe('2026-11-30');
    // The same task again: nothing changes.
    expect($this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertCreated()->json('data.id'))->toBe($first['id']);

    $this->travel(42)->minutes();
    $second = $this->postJson(Api::url($this->ws, "tasks/{$this->other['id']}/timer"), [], Api::key())->assertCreated()->json('data');
    $time = timeOf($this, $this->task['id']);
    expect($time['entries'][0]['minutes'])->toBe(42)->and($time['entries'][0]['running'])->toBeFalse()
        ->and($time['total_minutes'])->toBe(42)->and($time['running'])->toBeNull()
        ->and(timeOf($this, $this->other['id'])['running']['id'])->toBe($second['id']);

    // The topbar: the task runs here, so it is named.
    $this->getJson(Api::url($this->ws, 'timer'))->assertOk()->assertJsonPath('data.task_id', $this->other['id'])
        ->assertJsonPath('data.title', 'Approve pricing')->assertJsonPath('data.elsewhere', false);

    $this->travel(5)->minutes();
    $this->postJson('/api/v1/me/timer/stop')->assertOk()->assertJsonPath('data.stopped', true);
    expect(timeOf($this, $this->other['id'])['total_minutes'])->toBe(5);
    $this->getJson(Api::url($this->ws, 'timer'))->assertOk()->assertJsonPath('data', null);
    $this->postJson('/api/v1/me/timer/stop')->assertOk()->assertJsonPath('data.stopped', false);
});

it('refuses a start while my timer runs in another workspace — without saying which task or where', function () {
    $bravo = Tenancy::workspace('Bravo secret', [$this->t['member'] => 'owner']);
    $this->actingAs(Api::user($this->t['member']));
    $secret = $this->postJson(Api::url($bravo, 'tasks'), ['title' => 'Confidential merger plan'], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($bravo, "tasks/{$secret['id']}/timer"), [], Api::key())->assertCreated();

    $refused = $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertStatus(409)->assertJsonPath('code', 'timer_running_elsewhere');
    $body = $refused->getContent();
    expect($body)->not->toContain($secret['id'])->not->toContain('Confidential')->not->toContain($bravo['id'])->not->toContain($bravo['slug']);

    // The topbar on Alpha's pages: only "elsewhere".
    $running = $this->getJson(Api::url($this->ws, 'timer'))->assertOk();
    expect($running->json('data'))->toMatchArray(['elsewhere' => true, 'task_id' => null, 'title' => null, 'id' => null])
        ->and($running->getContent())->not->toContain('Confidential');

    // "Stop it" works from here, still without a word about it.
    $this->travel(3)->minutes();
    $stop = $this->postJson('/api/v1/me/timer/stop')->assertOk();
    expect($stop->json('data'))->toBe(['stopped' => true])->and($stop->getContent())->not->toContain($secret['id']);
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertCreated();
    // The stop was audited in Bravo, by its member.
    expect(Api::inScope($bravo, $this->t['member'], fn () => DB::table('time_entries')->where('task_id', $secret['id'])->value('minutes')))->toBe(3);
});

it('stops a timer left in a workspace the person has since left, so it no longer blocks', function () {
    $bravo = Tenancy::workspace('Bravo', [$this->t['member'] => 'member', $this->t['owner'] => 'owner']);
    $task = $this->postJson(Api::url($bravo, 'tasks'), ['title' => 'Left behind'], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($bravo, "tasks/{$task['id']}/timer"), [], Api::key())->assertCreated();
    DB::connection('pgsql_owner')->table('workspace_members')->where('workspace_id', $bravo['id'])->where('sub', $this->t['member'])->delete();

    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertStatus(409);
    $this->postJson('/api/v1/me/timer/stop')->assertOk()->assertJsonPath('data.stopped', true);
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertCreated();
});

it('logs manual time as a duration or from–to and sums the task with its subtasks', function () {
    logTime($this, $this->task['id'], ['minutes' => 100, 'spent_on' => '2026-11-30', 'note' => 'Copy variants A/B'])
        ->assertCreated()->assertJsonPath('data.minutes', 100)->assertJsonPath('data.source', 'manual')->assertJsonPath('data.note', 'Copy variants A/B');
    logTime($this, $this->sub['id'], ['started_at' => '2026-11-29T09:30:00Z', 'ended_at' => '2026-11-29T11:30:00Z'])
        ->assertCreated()->assertJsonPath('data.minutes', 120)->assertJsonPath('data.spent_on', '2026-11-29');
    $this->actingAs(Api::user($this->t['member2']));
    logTime($this, $this->task['id'], ['minutes' => 40])->assertCreated()->assertJsonPath('data.spent_on', '2026-11-30');

    $this->actingAs(Api::user($this->t['member']));
    $time = timeOf($this, $this->task['id']);
    expect($time['total_minutes'])->toBe(260)->and($time['task_minutes'])->toBe(140)->and($time['subtasks_minutes'])->toBe(120)
        ->and($time['my_minutes'])->toBe(220)
        // An editor reads only their own entries; the totals are everyone's.
        ->and($time['sees_all'])->toBeFalse()->and(collect($time['entries'])->pluck('sub')->unique()->all())->toBe([$this->t['member']]);
    expect(timeOf($this, $this->sub['id'])['total_minutes'])->toBe(120);

    // The project admin reads everyone's.
    $this->actingAs(Api::user($this->t['owner']));
    $all = timeOf($this, $this->task['id']);
    expect($all['sees_all'])->toBeTrue()->and(count($all['entries']))->toBe(2);
});

it('refuses impossible entries', function () {
    logTime($this, $this->task['id'], ['minutes' => 0])->assertUnprocessable();
    logTime($this, $this->task['id'], ['minutes' => 1441])->assertUnprocessable();
    logTime($this, $this->task['id'], [])->assertUnprocessable();
    logTime($this, $this->task['id'], ['started_at' => '2026-11-29T11:00:00Z', 'ended_at' => '2026-11-29T10:00:00Z'])->assertUnprocessable()->assertJsonPath('code', 'time_range_invalid');
    logTime($this, $this->task['id'], ['started_at' => '2026-11-28T10:00:00Z', 'ended_at' => '2026-11-29T11:00:00Z'])->assertUnprocessable()->assertJsonPath('code', 'time_too_long');
    logTime($this, $this->task['id'], ['minutes' => 30, 'started_at' => '2026-11-29T10:00:00Z', 'ended_at' => '2026-11-29T11:00:00Z'])->assertUnprocessable();
});

it('lets the author edit and delete their own entry with an Undo, nobody else', function () {
    $entry = logTime($this, $this->task['id'], ['minutes' => 30, 'note' => 'First pass'])->json('data');
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}/time-entries/{$entry['id']}"), ['minutes' => 45, 'note' => '=HYPERLINK("x")'])
        ->assertOk()->assertJsonPath('data.minutes', 45);

    // Another member does not change it; the workspace owner may edit (M6.10), never delete it.
    $this->actingAs(Api::user($this->t['member2']));
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}/time-entries/{$entry['id']}"), ['minutes' => 5])->assertForbidden();
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}/time-entries/{$entry['id']}"))->assertForbidden();
    $this->actingAs(Api::user($this->t['owner']));
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}/time-entries/{$entry['id']}"))->assertForbidden();
    // On another task's path it does not exist.
    $this->actingAs(Api::user($this->t['member']));
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->other['id']}/time-entries/{$entry['id']}"))->assertNotFound();

    $token = $this->deleteJson(Api::url($this->ws, "tasks/{$this->task['id']}/time-entries/{$entry['id']}"))->assertOk()->json('undo_token');
    expect(timeOf($this, $this->task['id'])['total_minutes'])->toBe(0);
    $this->postJson('/api/v1/undo/'.$token)->assertOk();
    expect(timeOf($this, $this->task['id'])['total_minutes'])->toBe(45);

    // A running timer keeps its amount until it stops.
    $timer = $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->json('data');
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}/time-entries/{$timer['id']}"), ['minutes' => 5])->assertUnprocessable()->assertJsonPath('code', 'timer_running');
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}/time-entries/{$timer['id']}"), ['note' => 'Hero copy'])->assertOk()->assertJsonPath('data.note', 'Hero copy');
});

it('keeps viewers from logging and answers 404 for a task one cannot see', function () {
    $this->actingAs(Api::user($this->t['owner']));
    $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Board only', 'visibility' => 'private'], Api::key())->json('data');
    $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $private['id']], Api::key())->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $private['id'], $this->t['member2'], 'viewer');
    $seen = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Seen', 'project_id' => $private['id']], Api::key())->json('data');

    $this->actingAs(Api::user($this->t['member']));
    logTime($this, $hidden['id'], ['minutes' => 10])->assertNotFound();
    $this->postJson(Api::url($this->ws, "tasks/{$hidden['id']}/timer"), [], Api::key())->assertNotFound();
    $this->getJson(Api::url($this->ws, "tasks/{$hidden['id']}/time"))->assertNotFound();

    $this->actingAs(Api::user($this->t['member2']));
    logTime($this, $seen['id'], ['minutes' => 10])->assertForbidden();
    $this->postJson(Api::url($this->ws, "tasks/{$seen['id']}/timer"), [], Api::key())->assertForbidden();
    expect(timeOf($this, $seen['id'])['can_log'])->toBeFalse();
});

it('exports a project\'s time for its admin and my own for me, formula-safe', function () {
    logTime($this, $this->task['id'], ['started_at' => '2026-11-30T08:30:00Z', 'ended_at' => '2026-11-30T10:10:00Z', 'note' => '=HYPERLINK("http://evil","x")']);
    $this->actingAs(Api::user($this->t['member2']));
    logTime($this, $this->sub['id'], ['minutes' => 120, 'spent_on' => '2026-11-29', 'note' => '@SUM(A1)']);

    $this->getJson(Api::url($this->ws, "time-entries/export?project={$this->project['id']}"))->assertForbidden();
    $mine = $this->get(Api::url($this->ws, 'time-entries/export'))->assertOk();
    expect($mine->headers->get('Content-Type'))->toContain('text/csv')->and($mine->headers->get('Content-Disposition'))->toContain('attachment');
    $lines = array_values(array_filter(explode("\n", ltrim($mine->getContent(), "\xEF\xBB\xBF"))));
    expect($lines)->toHaveCount(2)->and($lines[1])->toContain("'@SUM(A1)")->toContain('Check DE / RU length')->toContain('Website relaunch');

    $this->actingAs(Api::user($this->t['owner']));
    $csv = $this->get(Api::url($this->ws, "time-entries/export?project={$this->project['id']}"))->assertOk()->getContent();
    $rows = array_map(fn (string $l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF")))));
    expect($rows[0])->toBe(['Date', 'Person', 'Project', 'Task', 'Minutes', 'Note', 'Source', 'Start', 'End', 'Hours', 'Entry ID', 'Task ID'])
        ->and(count($rows))->toBe(3)
        ->and($rows[2][5])->toBe('\'=HYPERLINK("http://evil","x")')
        ->and($rows[2][4])->toBe('100')->and($rows[2][9])->toBe('1.67');
    // Another workspace's project does not exist here.
    $beta = Api::team('Beta');
    $this->actingAs(Api::user($beta['owner']));
    $this->get(Api::url($beta['ws'], "time-entries/export?project={$this->project['id']}"))->assertNotFound();
});

dataset('zones', [
    // [zone, the UTC start, the day it is for the author, local start in the CSV]
    'Europe/Budapest' => ['Europe/Budapest', '2026-11-29 23:30:00', '2026-11-30', '2026-11-30 00:30'],
    'UTC' => ['UTC', '2026-11-29 23:30:00', '2026-11-29', '2026-11-29 23:30'],
    'America/Mexico_City' => ['America/Mexico_City', '2026-11-30 03:00:00', '2026-11-29', '2026-11-29 21:00'],
]);

it('books a timer on the author\'s own calendar day and exports their local times', function (string $zone, string $start, string $day, string $local) {
    DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
    $this->travelTo(new DateTimeImmutable($start.' UTC'));
    $entry = $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertCreated()->json('data');
    expect($entry['spent_on'])->toBe($day);
    $this->travel(30)->minutes();
    $this->postJson('/api/v1/me/timer/stop')->assertOk();
    // A from–to entry without a day takes its start's day in the author's zone too.
    expect(logTime($this, $this->other['id'], ['started_at' => (new DateTimeImmutable($start.' UTC'))->format(DATE_ATOM), 'ended_at' => (new DateTimeImmutable($start.' UTC'))->modify('+1 hour')->format(DATE_ATOM)])->json('data.spent_on'))->toBe($day);

    $rows = array_map(fn (string $l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", ltrim($this->get(Api::url($this->ws, 'time-entries/export'))->assertOk()->getContent(), "\xEF\xBB\xBF")))));
    $timer = collect($rows)->first(fn (array $r) => ($r[6] ?? '') === 'timer');
    expect($timer[0])->toBe($day)->and($timer[7])->toBe($local)->and($timer[4])->toBe('30');
})->with('zones');

it('fills the Dashboard\'s logged time with the task and its subtasks', function () {
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['estimate_minutes' => 360], Api::ifMatch(1))->assertOk();
    $before = $this->getJson(Api::url($this->ws, "dashboard?project={$this->project['id']}"))->assertOk()->json('data.kpi.logged_minutes');
    logTime($this, $this->task['id'], ['minutes' => 60]);
    logTime($this, $this->sub['id'], ['minutes' => 200]);
    $kpi = $this->getJson(Api::url($this->ws, "dashboard?project={$this->project['id']}"))->assertOk()->json('data');
    expect($before)->toBe(0)->and($kpi['kpi']['logged_minutes'])->toBe(260)->and($kpi['kpi']['estimate_minutes'])->toBe(360)
        ->and(collect($kpi['time_by_assignee'])->sum('logged_minutes'))->toBe(260);
});

it('shows the running timer in the shell prop of every page', function () {
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer"), [], Api::key())->assertCreated();
    $this->get('/w/'.$this->ws['slug'].'/workload')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('shell.timer.task_id', $this->task['id'])->where('shell.timer.title', 'Review homepage hero copy')
        ->where('shell.timer.elsewhere', false)->where('shell.timer.started_at', '2026-11-30T10:00:00Z'));
});
