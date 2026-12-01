<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.3 part B — N9 Dashboard (spec 23.3, Figma 141:21924 + dev notes): KPIs, by section / project,
 * open and overdue by assignee, burn-up, milestones; time cards empty until M6.4 (T5). Its numbers
 * are the list's, never including a task the viewer cannot see (rule 2); cached, recalculated on change.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'], Api::key())->json('data');
});

function dbTask(object $test, array $body, ?string $project = null): array
{
    return $test->postJson(Api::url($test->ws, 'tasks'), ['project_id' => $project ?? $test->project['id'], ...$body], Api::key())->assertCreated()->json('data');
}

function dbDone(object $test, array $task): void
{
    $test->patchJson(Api::url($test->ws, "tasks/{$task['id']}"), ['completed' => true], Api::ifMatch($task['version']))->assertOk();
}

function dbGet(object $test, ?string $project = null): array
{
    return $test->getJson(Api::url($test->ws, 'dashboard'.($project === null ? '' : "?project={$project}")))->assertOk()->json('data');
}

it('counts what the list shows: open, done this week, overdue (and how many of them are high priority)', function () {
    $this->travelTo(new DateTimeImmutable('2026-11-20 10:00:00 UTC'));
    $old = dbTask($this, ['title' => 'Old one', 'due_on' => '2026-11-25', 'priority' => 'high']);
    dbTask($this, ['title' => 'Late too', 'due_on' => '2026-11-26']);
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $a = dbTask($this, ['title' => 'A', 'assignee_sub' => $this->t['member']]);
    dbTask($this, ['title' => 'B', 'assignee_sub' => $this->t['member']]);
    dbTask($this, ['title' => 'C', 'assignee_sub' => $this->t['admin']]);
    dbDone($this, $a);
    // A subtask is not a row of the list: it does not count.
    $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Sub', 'parent_id' => $old['id']], Api::key())->assertCreated();

    $data = dbGet($this, $this->project['id']);
    $board = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->assertOk()->json('data');

    expect($data['kpi']['total'])->toBe(count($board))
        ->and($data['kpi']['open'])->toBe(count(array_filter($board, fn ($t) => ! $t['completed'])))
        ->and($data['kpi']['open'])->toBe(4)
        ->and($data['kpi']['done_this_week'])->toBe(1)
        ->and($data['kpi']['overdue'])->toBe(2)
        ->and($data['kpi']['overdue_high'])->toBe(1)
        // the two old ones existed a week ago; the three new ones did not
        ->and($data['kpi']['open_change'])->toBe(2)
        ->and($data['open_by_assignee']['rows'][0])->toMatchArray(['sub' => null, 'count' => 2])
        ->and(collect($data['open_by_assignee']['rows'])->firstWhere('sub', $this->t['member'])['count'])->toBe(1)
        ->and($data['overdue_by_assignee']['rows'])->toHaveCount(1)
        ->and(array_sum(array_column($data['groups'], 'open')))->toBe(4)
        ->and(array_sum(array_column($data['groups'], 'done')))->toBe(1);
});

it('draws the burn-up from created and completed dates, one point per day of the last 30', function () {
    $this->travelTo(new DateTimeImmutable('2026-11-10 10:00:00 UTC'));
    $first = dbTask($this, ['title' => 'Early']);
    $this->travelTo(new DateTimeImmutable('2026-11-20 10:00:00 UTC'));
    dbTask($this, ['title' => 'Later']);
    dbDone($this, $first);
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));

    $burnup = collect(dbGet($this, $this->project['id'])['burnup'])->keyBy('day');

    expect($burnup)->toHaveCount(30)
        ->and($burnup['2026-11-09'])->toMatchArray(['scope' => 0, 'done' => 0])
        ->and($burnup['2026-11-10'])->toMatchArray(['scope' => 1, 'done' => 0])
        ->and($burnup['2026-11-20'])->toMatchArray(['scope' => 2, 'done' => 1])
        ->and($burnup['2026-11-30'])->toMatchArray(['scope' => 2, 'done' => 1]);
});

it('lists the milestones by date: done, overdue, at risk (open work due before it, within a week) or upcoming', function () {
    $signOff = dbTask($this, ['title' => 'Design sign-off', 'type' => 'milestone', 'due_on' => '2026-11-20']);
    dbDone($this, $signOff);
    dbTask($this, ['title' => 'Content freeze', 'type' => 'milestone', 'due_on' => '2026-12-04']);
    dbTask($this, ['title' => 'Photos', 'due_on' => '2026-12-03']);
    dbTask($this, ['title' => 'Website goes live', 'type' => 'milestone', 'due_on' => '2026-12-19']);
    dbTask($this, ['title' => 'Missed', 'type' => 'milestone', 'due_on' => '2026-11-27']);

    $milestones = dbGet($this, $this->project['id'])['milestones'];

    expect(array_column($milestones, 'title'))->toBe(['Design sign-off', 'Missed', 'Content freeze', 'Website goes live'])
        ->and(array_column($milestones, 'state'))->toBe(['done', 'overdue', 'at_risk', 'upcoming']);
});

it('never counts a task the viewer cannot see (rule 2), at workspace level either; a hidden project is 404', function () {
    dbTask($this, ['title' => 'Visible']);
    $this->actingAs(Api::user($this->t['member2']));
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    dbTask($this, ['title' => 'Hidden milestone', 'type' => 'milestone', 'due_on' => '2026-12-02'], $secret['id']);

    $this->actingAs(Api::user($this->t['member']));
    $all = dbGet($this);
    expect($all['scope'])->toBe('workspace')
        ->and($all['kpi']['open'])->toBe(1)
        ->and(array_column($all['milestones'], 'title'))->not->toContain('Hidden milestone')
        ->and(array_column($all['groups'], 'name'))->toBe(['Website relaunch']);
    $this->getJson(Api::url($this->ws, "dashboard?project={$secret['id']}"))->assertNotFound();

    $this->actingAs(Api::user($this->t['member2']));
    expect(dbGet($this)['kpi']['open'])->toBe(2);
});

it('recalculates after a task changes, though it is cached', function () {
    dbTask($this, ['title' => 'One']);
    expect(dbGet($this, $this->project['id'])['kpi']['open'])->toBe(1);
    dbTask($this, ['title' => 'Two']);
    app(DrainOutbox::class)->handle(500);

    expect(dbGet($this, $this->project['id'])['kpi']['open'])->toBe(2);
});

it('reads the time cards from the time entries (M6.4 LoggedTime): nothing logged is zero, no estimate is none', function () {
    dbTask($this, ['title' => 'One']);
    $data = dbGet($this, $this->project['id']);

    expect($data['kpi']['logged_minutes'])->toBe(0)
        ->and($data['kpi']['estimate_minutes'])->toBeNull()
        ->and($data['time_by_assignee'])->toBe([]);
});

it('M6.10 (Figma 154:26144): estimate vs logged per task, over-runs first, at most eight', function () {
    $setEstimate = fn (string $id, int $minutes) => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $id)->update(['estimate_minutes' => $minutes]));
    $landing = dbTask($this, ['title' => 'Translate landing']);
    $blog = dbTask($this, ['title' => 'Blog template']);
    dbTask($this, ['title' => 'Nothing estimated or logged']);
    $setEstimate($landing['id'], 960);
    $setEstimate($blog['id'], 840);
    $this->postJson(Api::url($this->ws, "tasks/{$landing['id']}/time-entries"), ['minutes' => 1080], Api::key())->assertCreated();
    $this->postJson(Api::url($this->ws, "tasks/{$blog['id']}/time-entries"), ['minutes' => 540], Api::key())->assertCreated();

    $rows = dbGet($this, $this->project['id'])['time_by_task'];

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['id' => $landing['id'], 'title' => 'Translate landing', 'estimate_minutes' => 960, 'logged_minutes' => 1080])
        ->and($rows[1])->toMatchArray(['id' => $blog['id'], 'estimate_minutes' => 840, 'logged_minutes' => 540]);
});
