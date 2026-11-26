<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-26 10:00:00 UTC')); // Thursday
    $this->t = Api::team('Alpha');
    $this->ws = $this->t['ws'];
    $this->me = $this->t['member'];
    $this->b = Tenancy::workspace('Bravo', [$this->t['owner'] => 'owner', $this->me => 'member']);
    $this->actingAs(Api::user($this->me));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->json('data');
});

function mine(object $test, array $ws, array $body): array
{
    return $test->postJson(Api::url($ws, 'tasks'), ['assignee_sub' => $test->me, ...$body], Api::key())->assertCreated()->json('data');
}

function day(object $test, string $query = ''): array
{
    return $test->getJson('/api/v1/me/day'.$query)->assertOk()->json();
}

function titles(array $block): array
{
    return array_column($block, 'title');
}

describe('My Day — M1.4', function () {
    it('sorts my tasks into Overdue, Today, Next 7 days and Later, across all my workspaces', function () {
        mine($this, $this->ws, ['title' => 'Late', 'due_on' => '2026-11-24']);
        mine($this, $this->ws, ['title' => 'Due today', 'due_on' => '2026-11-26']);
        mine($this, $this->b, ['title' => 'Bravo today', 'due_on' => '2026-11-26']);
        mine($this, $this->ws, ['title' => 'Monday', 'due_on' => '2026-11-30']);
        mine($this, $this->ws, ['title' => 'Someday']);
        mine($this, $this->ws, ['title' => 'Far', 'due_on' => '2027-01-15']);

        $day = day($this);
        expect(titles($day['blocks']['overdue']))->toBe(['Late'])
            ->and(titles($day['blocks']['today']))->toEqualCanonicalizing(['Due today', 'Bravo today'])
            ->and(titles($day['blocks']['next']))->toBe(['Monday'])
            ->and(titles($day['blocks']['later']))->toEqualCanonicalizing(['Someday', 'Far'])
            ->and($day['today'])->toBe('2026-11-26')
            ->and(collect($day['blocks']['today'])->firstWhere('title', 'Bravo today')['workspace']['name'])->toBe('Bravo')
            ->and(array_column($day['workspaces'], 'name'))->toEqualCanonicalizing(['Alpha', 'Bravo']);
    });

    it('narrows to one workspace, and refuses a workspace that is not mine', function () {
        mine($this, $this->ws, ['title' => 'Alpha task', 'due_on' => '2026-11-26']);
        mine($this, $this->b, ['title' => 'Bravo task', 'due_on' => '2026-11-26']);

        expect(titles(day($this, '?workspace='.$this->b['id'])['blocks']['today']))->toBe(['Bravo task']);

        $other = Tenancy::workspace('Charlie', [$this->t['owner'] => 'owner']);
        $this->getJson('/api/v1/me/day?workspace='.$other['id'])->assertNotFound();
    });

    it('never shows what I may not see — a private project I am not in, another workspace', function () {
        // member2's private project, and a task in it assigned to me written behind the API's back.
        $this->actingAs(Api::user($this->t['member2']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $hidden['id'])->update(['assignee_sub' => $this->me, 'due_on' => '2026-11-26']));
        $other = Tenancy::workspace('Charlie', [$this->t['owner'] => 'owner']);
        Api::inScope($other, $this->t['owner'], function () use ($other) {
            $id = (string) Str::ulid();
            DB::table('tasks')->insert(['id' => $id, 'workspace_id' => $other['id'], 'root_id' => $id, 'title' => 'Foreign', 'assignee_sub' => $this->me, 'due_on' => '2026-11-26', 'position' => 'a0', 'created_by' => $this->t['owner'], 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->actingAs(Api::user($this->me));
        $all = collect(day($this)['blocks'])->flatten(1)->pluck('title')->all();
        expect($all)->not->toContain('Hidden')->not->toContain('Foreign');
    });

    it('shows a guest only the shared projects’ tasks', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $shared = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Shared'], Api::key())->json('data');
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Internal'], Api::key())->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $shared['id'], $this->t['guest'], 'commenter');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'For the guest', 'project_id' => $shared['id'], 'assignee_sub' => $this->t['guest'], 'due_on' => '2026-11-26'], Api::key())->assertCreated();
        $internal = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Internal only', 'project_id' => $other['id'], 'due_on' => '2026-11-26'], Api::key())->json('data');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $internal['id'])->update(['assignee_sub' => $this->t['guest']]));

        $this->actingAs(Api::user($this->t['guest']));
        expect(titles(day($this)['blocks']['today']))->toBe(['For the guest']);
    });

    it('plans a task for today without touching its due date, and keeps it "from yesterday" after midnight', function () {
        $task = mine($this, $this->ws, ['title' => 'Write brief', 'due_on' => '2026-12-10']);
        $this->putJson(Api::url($this->ws, "tasks/{$task['id']}/my-day"), [])->assertOk()->assertJsonPath('data.date', '2026-11-26');

        $today = day($this)['blocks']['today'];
        expect(titles($today))->toBe(['Write brief'])->and($today[0]['my_day']['carried'])->toBeFalse()
            ->and($this->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->json('data.due_on'))->toBe('2026-12-10');

        $this->travelTo(new DateTimeImmutable('2026-11-27 08:00:00 UTC'));
        $today = day($this)['blocks']['today'];
        expect(titles($today))->toBe(['Write brief'])->and($today[0]['my_day']['carried'])->toBeTrue();

        $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/my-day"))->assertOk();
        expect(titles(day($this)['blocks']['today']))->toBe([]);
    });

    it('keeps what I finished today in a done group, and counts the day', function () {
        $a = mine($this, $this->ws, ['title' => 'A', 'due_on' => '2026-11-26']);
        mine($this, $this->ws, ['title' => 'B', 'due_on' => '2026-11-26']);
        $this->patchJson(Api::url($this->ws, "tasks/{$a['id']}"), ['completed' => true], Api::ifMatch(1))->assertOk();

        $day = day($this);
        expect(titles($day['blocks']['done']))->toBe(['A'])->and(titles($day['blocks']['today']))->toBe(['B'])
            ->and($day['summary'])->toBe(['done' => 1, 'total' => 2]);
    });

    it('orders Today by my own order', function () {
        $x = mine($this, $this->ws, ['title' => 'X']);
        $y = mine($this, $this->ws, ['title' => 'Y']);
        $this->putJson(Api::url($this->ws, "tasks/{$x['id']}/my-day"), [])->assertOk();
        $this->putJson(Api::url($this->ws, "tasks/{$y['id']}/my-day"), ['before_id' => $x['id']])->assertOk();

        expect(titles(day($this)['blocks']['today']))->toBe(['Y', 'X']);
    });
});

describe('My Day order, time zones and isolation — M1.4 review', function () {
    it('orders the whole Today list across workspaces, planning due-today and carried tasks on the way', function () {
        $due = mine($this, $this->ws, ['title' => 'Due today', 'due_on' => '2026-11-26']);
        $bravo = mine($this, $this->b, ['title' => 'Bravo', 'due_on' => '2026-11-26']);
        $carried = mine($this, $this->ws, ['title' => 'Carried']);
        $this->putJson(Api::url($this->ws, "tasks/{$carried['id']}/my-day"), ['date' => '2026-11-25'])->assertOk();

        $this->putJson('/api/v1/me/day/order', ['task_ids' => [$bravo['id'], $carried['id'], $due['id']]])->assertOk();

        $today = day($this)['blocks']['today'];
        expect(titles($today))->toBe(['Bravo', 'Carried', 'Due today'])
            ->and(collect($today)->firstWhere('title', 'Carried')['my_day']['carried'])->toBeFalse();
    });

    it('refuses to order a task I cannot see (404, nothing written)', function () {
        $mine = mine($this, $this->ws, ['title' => 'Mine', 'due_on' => '2026-11-26']);
        $other = Tenancy::workspace('Charlie', [$this->t['owner'] => 'owner']);
        $foreign = Api::inScope($other, $this->t['owner'], function () use ($other) {
            $id = (string) Str::ulid();
            DB::table('tasks')->insert(['id' => $id, 'workspace_id' => $other['id'], 'root_id' => $id, 'title' => 'Foreign', 'position' => 'a0', 'created_by' => $this->t['owner'], 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });

        $this->putJson('/api/v1/me/day/order', ['task_ids' => [$mine['id'], $foreign]])->assertNotFound();
        expect(day($this)['blocks']['today'][0]['my_day'])->toBeNull();
    });

    it('answers 404 for a real task of another workspace under my own slug (plan / unplan)', function () {
        $other = Tenancy::workspace('Charlie', [$this->t['owner'] => 'owner']);
        $foreign = Api::inScope($other, $this->t['owner'], function () use ($other) {
            $id = (string) Str::ulid();
            DB::table('tasks')->insert(['id' => $id, 'workspace_id' => $other['id'], 'root_id' => $id, 'title' => 'Foreign', 'position' => 'a0', 'created_by' => $this->t['owner'], 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });

        $this->putJson(Api::url($this->ws, "tasks/{$foreign}/my-day"), [])->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "tasks/{$foreign}/my-day"))->assertNotFound();
        $this->getJson('/api/v1/me/day?workspace[]=x')->assertNotFound();
    });

    it('counts only today’s work as done today — not a far-off task finished early', function () {
        $later = mine($this, $this->ws, ['title' => 'January', 'due_on' => '2027-01-15']);
        $this->patchJson(Api::url($this->ws, "tasks/{$later['id']}"), ['completed' => true], Api::ifMatch(1))->assertOk();

        $day = day($this);
        expect(titles($day['blocks']['done']))->toBe([])->and($day['summary'])->toBe(['done' => 0, 'total' => 0]);
    });

    it('uses my time zone for "today", a timed due date and the done-today boundary', function () {
        DB::table('user_profiles')->where('sub', $this->me)->update(['timezone' => 'America/Los_Angeles']);
        $this->travelTo(new DateTimeImmutable('2026-11-27 05:00:00 UTC')); // 21:00 on the 26th in Los Angeles

        mine($this, $this->ws, ['title' => 'Tonight', 'due_at' => '2026-11-27T06:30:00Z']); // 22:30 on the 26th there
        $done = mine($this, $this->ws, ['title' => 'Done this evening', 'due_on' => '2026-11-26']);
        $this->patchJson(Api::url($this->ws, "tasks/{$done['id']}"), ['completed' => true], Api::ifMatch(1))->assertOk();

        $day = day($this);
        expect($day['today'])->toBe('2026-11-26')
            ->and(titles($day['blocks']['today']))->toBe(['Tonight'])
            ->and(titles($day['blocks']['done']))->toBe(['Done this evening']);
    });

    it('puts a task planned beyond the week but due this week on its due day in "next"', function () {
        $task = mine($this, $this->ws, ['title' => 'Planned late', 'due_on' => '2026-11-28']);
        $this->putJson(Api::url($this->ws, "tasks/{$task['id']}/my-day"), ['date' => '2026-12-20'])->assertOk();

        $next = day($this)['blocks']['next'];
        expect(titles($next))->toBe(['Planned late'])->and($next[0]['day'])->toBe('2026-11-28');
    });
});

describe('My Day across workspaces — M1 review', function () {
    it('puts a newly planned task after the whole day, whichever workspace the others are in', function () {
        $a = mine($this, $this->ws, ['title' => 'A1']);
        $b = mine($this, $this->b, ['title' => 'B1']);
        $c = mine($this, $this->ws, ['title' => 'A2']);
        $this->putJson('/api/v1/me/day/order', ['task_ids' => [$a['id'], $b['id']]])->assertOk();
        $this->putJson(Api::url($this->ws, "tasks/{$c['id']}/my-day"), [])->assertOk();

        expect(titles(day($this)['blocks']['today']))->toBe(['A1', 'B1', 'A2']);
        $positions = collect(day($this)['blocks']['today'])->pluck('my_day.position')->all();
        expect(count(array_unique($positions)))->toBe(3);
    });

    it('places before a neighbour that lives in another workspace', function () {
        $a = mine($this, $this->ws, ['title' => 'A1']);
        $b = mine($this, $this->b, ['title' => 'B1']);
        $this->putJson('/api/v1/me/day/order', ['task_ids' => [$b['id']]])->assertOk();
        $this->putJson(Api::url($this->ws, "tasks/{$a['id']}/my-day"), ['before_id' => $b['id']])->assertOk();

        expect(titles(day($this)['blocks']['today']))->toBe(['A1', 'B1']);
    });
});

describe('Undo — M1.5', function () {
    it('brings a task back to Today on its day and in its place after "remove from Today"', function () {
        $first = mine($this, $this->ws, ['title' => 'First']);
        $second = mine($this, $this->ws, ['title' => 'Second']);
        $this->putJson(Api::url($this->ws, "tasks/{$first['id']}/my-day"), ['date' => '2026-11-25'])->assertOk();
        $this->putJson(Api::url($this->ws, "tasks/{$second['id']}/my-day"), [])->assertOk();
        $before = collect(day($this)['blocks']['today'])->firstWhere('title', 'First')['my_day'];

        $token = $this->deleteJson(Api::url($this->ws, "tasks/{$first['id']}/my-day"))->assertOk()->json('undo_token');
        expect($token)->toBeString()->and(titles(day($this)['blocks']['today']))->toBe(['Second']);

        $this->postJson("/api/v1/undo/{$token}")->assertOk();
        $after = collect(day($this)['blocks']['today'])->firstWhere('title', 'First')['my_day'];
        expect($after)->toBe($before)->and(titles(day($this)['blocks']['today']))->toBe(['First', 'Second']);
    });

    it('gives no Undo when the task was not on my day', function () {
        $task = mine($this, $this->ws, ['title' => 'Never planned']);
        expect($this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/my-day"))->assertOk()->json('undo_token'))->toBeNull();
    });
});

describe('Quick add — M1.4', function () {
    it('adds a task that is mine, private and in today’s My Day by default', function () {
        $task = $this->postJson(Api::url($this->ws, 'quick-add'), ['text' => 'Call the printer'], Api::key())->assertCreated()->json('data');

        expect($task)->toMatchArray(['title' => 'Call the printer', 'assignee_sub' => $this->me, 'due_on' => null, 'projects' => []]);
        expect(titles(day($this)['blocks']['today']))->toBe(['Call the printer']);
    });

    it('turns recognised words into fields, in the person’s language', function () {
        DB::table('user_profiles')->where('sub', $this->me)->update(['locale' => 'hu']);
        $task = $this->postJson(Api::url($this->ws, 'quick-add'), ['text' => 'Ajánlat küldése holnap #launch @'.explode(' ', Api::user($this->t['member2'])->name)[1].' !!'], Api::key())
            ->assertCreated()->json('data');

        expect($task)->toMatchArray(['title' => 'Ajánlat küldése', 'due_on' => '2026-11-27', 'priority' => 'high', 'assignee_sub' => $this->t['member2']])
            ->and($task['projects'][0]['project_id'])->toBe($this->project['id'])
            ->and($task['projects'][0]['section_name'])->toBe('To do');
    });

    it('previews the tokens while typing, and keeps text the person turned back into plain text', function () {
        $this->postJson(Api::url($this->ws, 'quick-add/parse'), ['text' => 'Ship tomorrow #launch'])->assertOk()
            ->assertJsonPath('data.title', 'Ship')
            ->assertJsonPath('data.tokens.0.type', 'due')
            ->assertJsonPath('data.tokens.1.value', $this->project['id']);
        $this->postJson(Api::url($this->ws, 'quick-add/parse'), ['text' => 'Ship tomorrow', 'literal' => ['tomorrow']])->assertOk()
            ->assertJsonPath('data.title', 'Ship tomorrow')->assertJsonPath('data.tokens', []);
    });

    it('does not offer a project the person may not add tasks to', function () {
        $this->actingAs(Api::user($this->t['guest']));
        $this->postJson(Api::url($this->ws, 'quick-add/parse'), ['text' => 'Note #launch'])->assertOk()->assertJsonPath('data.tokens', []);
    });

    it('needs a title besides the recognised words', function () {
        $this->postJson(Api::url($this->ws, 'quick-add'), ['text' => 'tomorrow !!'], Api::key())->assertStatus(422)->assertJsonValidationErrors(['text']);
    });
});
