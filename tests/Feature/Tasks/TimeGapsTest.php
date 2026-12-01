<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.10 part 4 — the M6.4 gaps (Figma 155:25884, dev notes 155:26242): future days refused (422
 * future_date), the workspace admin edits anyone's entry (audited), a Pomodoro round as an entry,
 * my timer elsewhere told to me (its workspace's name — mine to know), "Stop it & start here" with
 * an Undo, and the CSV's scopes (task / project / workspace for admins), fixed columns, BOM, ";" for hu.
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
    $this->actingAs(Api::user($this->t['member']));
});

function entryUrl(object $test, string $taskId, ?string $entryId = null): string
{
    return Api::url($test->ws, "tasks/{$taskId}/time-entries".($entryId === null ? '' : "/{$entryId}"));
}

it('refuses time on a future day — logging and editing alike (422 future_date)', function () {
    $this->postJson(entryUrl($this, $this->task['id']), ['minutes' => 30, 'spent_on' => '2026-12-01'], Api::key())
        ->assertUnprocessable()->assertJsonPath('code', 'future_date');
    $this->postJson(entryUrl($this, $this->task['id']), ['started_at' => '2026-12-01T09:00:00Z', 'ended_at' => '2026-12-01T10:00:00Z'], Api::key())
        ->assertUnprocessable()->assertJsonPath('code', 'future_date');
    $entry = $this->postJson(entryUrl($this, $this->task['id']), ['minutes' => 30, 'spent_on' => '2026-11-30'], Api::key())->assertCreated()->json('data');
    $this->patchJson(entryUrl($this, $this->task['id'], $entry['id']), ['spent_on' => '2026-12-02'])->assertUnprocessable()->assertJsonPath('code', 'future_date');

    // "Today" is the author's own: in Tokyo it is already 1 December.
    DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => 'Asia/Tokyo']);
    $this->travelTo(new DateTimeImmutable('2026-11-30 20:00:00 UTC'));
    $this->postJson(entryUrl($this, $this->task['id']), ['minutes' => 30, 'spent_on' => '2026-12-01'], Api::key())->assertCreated();
});

it('lets a workspace admin edit anyone\'s entry (audited), never a member; delete stays the author\'s', function () {
    $entry = $this->postJson(entryUrl($this, $this->task['id']), ['minutes' => 30, 'note' => 'First pass'], Api::key())->json('data');

    $this->actingAs(Api::user($this->t['member2']));
    $this->patchJson(entryUrl($this, $this->task['id'], $entry['id']), ['minutes' => 5])->assertForbidden();

    $this->actingAs(Api::user($this->t['admin']));
    $summary = $this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/time"))->assertOk()->json('data');
    $row = collect($summary['entries'])->firstWhere('id', $entry['id']);
    expect($row)->not->toBeNull()->and($row['can_edit'])->toBeTrue()->and($row['can_delete'])->toBeFalse()->and($row['mine'])->toBeFalse();
    $this->patchJson(entryUrl($this, $this->task['id'], $entry['id']), ['minutes' => 45])->assertOk()->assertJsonPath('data.minutes', 45);
    $this->deleteJson(entryUrl($this, $this->task['id'], $entry['id']))->assertForbidden();
    $audit = Api::inScope($this->ws, $this->t['admin'], fn () => DB::table('audit_logs')->where('action', 'time.edited')->orderByDesc('id')->first(), 'admin');
    expect($audit->actor_sub)->toBe($this->t['admin'])->and(json_decode((string) $audit->after, true))->toMatchArray(['minutes' => 45, 'by_admin' => true]);

    // The author's own view says what they may do.
    $this->actingAs(Api::user($this->t['member']));
    $mine = collect($this->getJson(Api::url($this->ws, "tasks/{$this->task['id']}/time"))->json('data.entries'))->firstWhere('id', $entry['id']);
    expect($mine)->toMatchArray(['can_edit' => true, 'can_delete' => true, 'mine' => true]);
});

it('books a finished Pomodoro round as an entry with source pomodoro', function () {
    $entry = $this->postJson(entryUrl($this, $this->task['id']), ['minutes' => 25, 'source' => 'pomodoro'], Api::key())->assertCreated()->json('data');
    expect($entry)->toMatchArray(['source' => 'pomodoro', 'minutes' => 25]);
    $this->postJson(entryUrl($this, $this->task['id']), ['minutes' => 25, 'source' => 'timer'], Api::key())->assertUnprocessable();
});

it('keeps the Pomodoro settings per person with the three switches', function () {
    expect($this->patchJson('/api/v1/me/preferences', [])->assertOk()->json('data.pomodoro'))
        ->toBe(['focus' => 25, 'short' => 5, 'long' => 15, 'rounds' => 4, 'log' => true, 'sound' => true, 'auto_start' => false]);
    $this->patchJson('/api/v1/me/preferences', ['pomodoro' => ['focus' => 30, 'short' => 5, 'long' => 15, 'rounds' => 4, 'log' => false, 'sound' => false, 'auto_start' => true]])->assertOk()
        ->assertJsonPath('data.pomodoro.log', false)->assertJsonPath('data.pomodoro.auto_start', true);
    $this->patchJson('/api/v1/me/preferences', ['pomodoro' => ['focus' => 30, 'short' => 5, 'long' => 15, 'rounds' => 4, 'sound' => 'loud']])->assertUnprocessable();
});

it('tells me where my own timer runs — and "Stop it & start here" switches with an Undo', function () {
    $bravo = Tenancy::workspace('Venture Co', [$this->t['member'] => 'owner']);
    $there = $this->postJson(Api::url($bravo, 'tasks'), ['title' => 'Blog template'], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($bravo, "tasks/{$there['id']}/timer"), [], Api::key())->assertCreated();
    $this->travel(72)->minutes();

    // Mine to know: the workspace and how long (the 409 itself still says nothing).
    $mine = $this->getJson('/api/v1/me/timer')->assertOk()->json('data');
    expect($mine['workspace'])->toBe(['name' => 'Venture Co', 'slug' => $bravo['slug']])
        ->and($mine['task_id'])->toBe($there['id'])->and($mine['started_at'])->toBe('2026-11-30T10:00:00Z');

    $switched = $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer/take-over"), [], Api::key())->assertCreated();
    expect($switched->json('stopped'))->toBe(['minutes' => 72, 'workspace' => 'Venture Co'])
        ->and($switched->json('data.task_id'))->toBe($this->task['id']);
    expect(Api::inScope($bravo, $this->t['member'], fn () => DB::table('time_entries')->where('task_id', $there['id'])->value('minutes')))->toBe(72);

    // Undo: the new one goes, the old one runs on as before.
    $this->postJson('/api/v1/undo/'.$switched->json('undo_token'))->assertOk();
    expect(DB::table('time_entries')->where('task_id', $this->task['id'])->count())->toBe(0);
    $back = Api::inScope($bravo, $this->t['member'], fn () => DB::table('time_entries')->where('task_id', $there['id'])->first());
    expect($back->ended_at)->toBeNull()->and($back->minutes)->toBeNull();
    expect($this->getJson('/api/v1/me/timer')->json('data.workspace.name'))->toBe('Venture Co');

    // Nothing running: take-over is a plain start; nothing to say.
    $this->postJson('/api/v1/me/timer/stop')->assertOk();
    expect($this->getJson('/api/v1/me/timer')->json('data'))->toBeNull();
    $plain = $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer/take-over"), [], Api::key())->assertCreated();
    expect($plain->json('stopped'))->toBeNull();
});

it('leaves my timer elsewhere running when the take-over here is not allowed — a viewer, a task in the trash (closing review I2)', function () {
    $bravo = Tenancy::workspace('Venture Co', [$this->t['member'] => 'owner']);
    $there = $this->postJson(Api::url($bravo, 'tasks'), ['title' => 'Blog template'], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($bravo, "tasks/{$there['id']}/timer"), [], Api::key())->assertCreated();
    $running = fn () => Api::inScope($bravo, $this->t['member'], fn () => DB::table('time_entries')->where('task_id', $there['id'])->whereNull('ended_at')->count());

    // A viewer on this project may not log time here.
    $role = fn (string $r) => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->update(['role' => $r]));
    $role('viewer');
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/timer/take-over"), [], Api::key())->assertForbidden();
    expect($running())->toBe(1);

    // A task in the trash takes no time either.
    $role('editor');
    $this->deleteJson(Api::url($this->ws, "tasks/{$this->sub['id']}"))->assertOk();
    $this->postJson(Api::url($this->ws, "tasks/{$this->sub['id']}/timer/take-over"), [], Api::key())->assertNotFound();
    expect($running())->toBe(1);
});

it('says no workspace for a timer left where I am no longer a member', function () {
    $bravo = Tenancy::workspace('Gone', [$this->t['member'] => 'member', $this->t['owner'] => 'owner']);
    $task = $this->postJson(Api::url($bravo, 'tasks'), ['title' => 'Left behind'], Api::key())->assertCreated()->json('data');
    $this->postJson(Api::url($bravo, "tasks/{$task['id']}/timer"), [], Api::key())->assertCreated();
    Api::inScope($bravo, $this->t['owner'], fn () => DB::table('workspace_members')->where('workspace_id', $bravo['id'])->where('sub', $this->t['member'])->delete());

    $mine = $this->getJson('/api/v1/me/timer')->assertOk();
    expect($mine->json('data.workspace'))->toBeNull()->and($mine->json('data.task_id'))->toBeNull()->and($mine->getContent())->not->toContain('Left behind')->not->toContain($bravo['slug']);
});

it('exports the CSV by scope — task, project, workspace (admins) — in the fixed column order, BOM, ";" for hu', function () {
    $this->postJson(entryUrl($this, $this->task['id']), ['minutes' => 60, 'note' => 'Hero', 'spent_on' => '2026-11-28'], Api::key())->assertCreated();
    $this->postJson(entryUrl($this, $this->sub['id']), ['minutes' => 30, 'note' => 'Lengths', 'spent_on' => '2026-11-29'], Api::key())->assertCreated();
    $this->actingAs(Api::user($this->t['member2']));
    $other = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Pricing', 'project_id' => $this->project['id']], Api::key())->json('data');
    $this->postJson(entryUrl($this, $other['id']), ['minutes' => 15, 'spent_on' => '2026-11-30'], Api::key())->assertCreated();

    $rows = function (string $query, string $sep = ','): array {
        $res = $this->get(Api::url($this->ws, 'time-entries/export?'.$query))->assertOk();
        expect(str_starts_with($res->getContent(), "\xEF\xBB\xBF"))->toBeTrue()->and($res->headers->get('Content-Disposition'))->toContain('attachment');

        return array_map(fn (string $l) => str_getcsv($l, $sep, '"', ''), array_values(array_filter(explode("\n", substr($res->getContent(), 3)))));
    };

    // A member: the task scope is their own entries on it and its subtasks.
    $this->actingAs(Api::user($this->t['member']));
    $task = $rows("scope=task&task={$this->task['id']}");
    expect(array_slice($task[0], 0, 7))->toBe(['Date', 'Person', 'Project', 'Task', 'Minutes', 'Note', 'Source'])
        ->and(count($task))->toBe(3)
        ->and($task[1][3])->toBe('Review homepage hero copy')->and($task[1][4])->toBe('60')->and($task[1][6])->toBe('manual');
    // The date range.
    expect(count($rows("scope=task&task={$this->task['id']}&from=2026-11-29&to=2026-11-30")))->toBe(2);
    // A member's project scope is their own; the workspace scope is for admins.
    expect(count($rows("scope=project&project={$this->project['id']}")))->toBe(3);
    $this->get(Api::url($this->ws, 'time-entries/export?scope=workspace'))->assertForbidden();

    // An admin: everyone's, in the workspace.
    $this->actingAs(Api::user($this->t['admin']));
    expect(count($rows('scope=workspace')))->toBe(4);

    // Hungarian: ";" between the cells.
    DB::table('user_profiles')->where('sub', $this->t['admin'])->update(['locale' => 'hu']);
    $hu = $rows('scope=workspace', ';');
    expect($hu[0])->toBe(['Date', 'Person', 'Project', 'Task', 'Minutes', 'Note', 'Source', 'Start', 'End', 'Hours', 'Entry ID', 'Task ID']);
    // The earlier /v1 link (no scope) keeps its own columns and "," — for hu too.
    $old = $rows("project={$this->project['id']}");
    expect($old[0])->toBe(['Date', 'Start', 'End', 'Minutes', 'Hours', 'Person', 'Task', 'Project', 'Note', 'Source', 'Entry ID', 'Task ID'])
        ->and(count($old))->toBe(4);
    expect($rows('')[0][3])->toBe('Minutes');

    // A task one cannot see: 404, never 422.
    $beta = Api::team('Beta');
    $this->actingAs(Api::user($beta['owner']));
    $this->get(Api::url($beta['ws'], "time-entries/export?scope=task&task={$this->task['id']}"))->assertNotFound();
});
