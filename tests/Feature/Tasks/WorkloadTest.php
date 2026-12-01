<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.3 part B — N8 Workload (spec 23.3, Figma 141:21436 + dev notes): people × weeks; hours from
 * estimate_minutes spread over the working days, or task counts; capacity less out-of-office;
 * only the tasks the viewer can see (rule 2); a guest sees only themself; capacity edits by role.
 */
beforeEach(function () {
    // Monday 30 Nov 2026: the weeks below start on Sunday 29 Nov (en) — the tasks sit mid-week either way.
    $this->travelTo(new DateTimeImmutable('2026-11-30 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch', 'template' => 'kanban'], Api::key())->json('data');
});

function wlTask(object $test, array $body, ?int $estimate = null, ?string $project = null): array
{
    $task = $test->postJson(Api::url($test->ws, 'tasks'), ['project_id' => $project ?? $test->project['id'], ...$body], Api::key())->assertCreated()->json('data');
    if ($estimate !== null) {
        Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('tasks')->where('id', $task['id'])->update(['estimate_minutes' => $estimate]));
    }

    return $task;
}

function wlGet(object $test, array $query = []): array
{
    return $test->getJson(Api::url($test->ws, 'workload?'.http_build_query(['from' => '2026-11-30', ...$query])))->assertOk()->json('data');
}

function wlRow(array $data, string $sub): array
{
    return collect($data['people'])->firstWhere('sub', $sub) ?? throw new RuntimeException("no row for {$sub}");
}

it('spreads an estimate evenly over the working days between start and due', function () {
    // 10 h over two working weeks (Mon 30 Nov – Fri 11 Dec): 5 h in each.
    wlTask($this, ['title' => 'Translate landing', 'assignee_sub' => $this->t['member'], 'start_on' => '2026-11-30', 'due_on' => '2026-12-11'], 600);

    $data = wlGet($this);
    $row = wlRow($data, $this->t['member']);

    expect($data['default_mode'])->toBe('hours')
        ->and(count($data['weeks']))->toBe(6)
        ->and($row['cells'][0]['minutes'])->toBe(300)
        ->and($row['cells'][1]['minutes'])->toBe(300)
        ->and($row['cells'][2]['minutes'])->toBe(0)
        ->and($row['cells'][0]['count'])->toBe(1)
        ->and($row['cells'][1]['count'])->toBe(1)
        ->and($row['cells'][0]['capacity_minutes'])->toBe(40 * 60)
        ->and($data['tasks'][0]['title'])->toBe('Translate landing');
});

it('counts tasks when nobody estimated anything, and puts a task without a start on its due day', function () {
    wlTask($this, ['title' => 'Blog template', 'assignee_sub' => $this->t['member'], 'due_on' => '2026-12-09']);
    $done = wlTask($this, ['title' => 'Done already', 'assignee_sub' => $this->t['member'], 'due_on' => '2026-12-09']);
    $this->patchJson(Api::url($this->ws, "tasks/{$done['id']}"), ['completed' => true], Api::ifMatch($done['version']))->assertOk();
    // No due date: not scheduled, not counted.
    wlTask($this, ['title' => 'Someday', 'assignee_sub' => $this->t['member']]);

    $data = wlGet($this);
    $row = wlRow($data, $this->t['member']);

    expect($data['default_mode'])->toBe('count')
        ->and(array_column($row['cells'], 'count'))->toBe([0, 1, 0, 0, 0, 0])
        ->and($row['cells'][1]['unestimated'])->toBe(1);
});

it('subtracts out-of-office working days from the capacity, and marks a week away in full', function () {
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 30])->assertOk()->assertJsonPath('data.hours_per_week', 30);
    // Away Wed 9 – Fri 18 Dec: three working days of the second week, all of the third.
    DB::table('user_out_of_office')->insert(['sub' => $this->t['member'], 'starts_on' => '2026-12-09', 'ends_on' => '2026-12-18', 'created_at' => now(), 'updated_at' => now()]);

    $row = wlRow(wlGet($this), $this->t['member']);

    expect($row['hours_per_week'])->toBe(30)
        ->and($row['cells'][0]['capacity_minutes'])->toBe(30 * 60)->and($row['cells'][0]['away'])->toBeNull()
        ->and($row['cells'][1]['capacity_minutes'])->toBe(12 * 60)->and($row['cells'][1]['away'])->toBe('partial')
        ->and($row['cells'][2]['capacity_minutes'])->toBe(0)->and($row['cells'][2]['away'])->toBe('full');
});

it('counts only the tasks the viewer can see (rule 2)', function () {
    // member2's private project: its task, assigned to member2, is invisible to member.
    $this->actingAs(Api::user($this->t['member2']));
    $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    wlTask($this, ['title' => 'Hidden plan', 'assignee_sub' => $this->t['member2'], 'due_on' => '2026-12-02'], 120, $private['id']);
    // and a private task of member2's own (no project).
    $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'My own', 'assignee_sub' => $this->t['member2'], 'due_on' => '2026-12-02'], Api::key())->assertCreated();

    $this->actingAs(Api::user($this->t['member']));
    $mine = wlGet($this);
    expect(wlRow($mine, $this->t['member2'])['cells'][0]['count'])->toBe(0)
        ->and(collect($mine['tasks'])->pluck('title')->all())->not->toContain('Hidden plan')->not->toContain('My own');

    // member2 sees both.
    $this->actingAs(Api::user($this->t['member2']));
    expect(wlRow(wlGet($this), $this->t['member2'])['cells'][0]['count'])->toBe(2);
});

it('shows a guest only themself, and only what they can see', function () {
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'editor');
    wlTask($this, ['title' => 'For the guest', 'assignee_sub' => $this->t['guest'], 'due_on' => '2026-12-02']);
    wlTask($this, ['title' => 'Not for them', 'assignee_sub' => $this->t['member'], 'due_on' => '2026-12-02']);

    $this->actingAs(Api::user($this->t['guest']));
    $data = wlGet($this);

    expect(array_column($data['people'], 'sub'))->toBe([$this->t['guest']])
        ->and(collect($data['tasks'])->pluck('title')->all())->toBe(['For the guest'])
        ->and($data['capacity_edit'])->toBe('none');
});

it('narrows to one project: its people and its tasks; a project the viewer cannot see is 404', function () {
    $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'], Api::key())->json('data');
    wlTask($this, ['title' => 'Here', 'assignee_sub' => $this->t['member'], 'due_on' => '2026-12-02']);
    wlTask($this, ['title' => 'Elsewhere', 'assignee_sub' => $this->t['admin'], 'due_on' => '2026-12-02'], null, $other['id']);

    $data = wlGet($this, ['project' => $this->project['id']]);
    expect(collect($data['tasks'])->pluck('title')->all())->toBe(['Here'])
        ->and(array_column($data['people'], 'sub'))->toContain($this->t['member'])->not->toContain($this->t['admin']);

    $this->actingAs(Api::user($this->t['member2']));
    $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $this->actingAs(Api::user($this->t['member']));
    $this->getJson(Api::url($this->ws, "workload?project={$secret['id']}"))->assertNotFound();
});

it('moves a task to another week and person by the task PATCH (If-Match), and 409s on a stale version', function () {
    $task = wlTask($this, ['title' => 'Drag me', 'assignee_sub' => $this->t['member'], 'start_on' => '2026-12-01', 'due_on' => '2026-12-02'], 240);
    $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['start_on' => '2026-12-08', 'due_on' => '2026-12-09', 'assignee_sub' => $this->t['admin']], Api::ifMatch($task['version']))->assertOk();
    $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['due_on' => '2026-12-16'], Api::ifMatch($task['version']))
        ->assertStatus(409)->assertJsonPath('current.assignee_sub', $this->t['admin']);

    $data = wlGet($this);
    expect(wlRow($data, $this->t['member'])['cells'][0]['minutes'])->toBe(0)
        ->and(wlRow($data, $this->t['admin'])['cells'][1]['minutes'])->toBe(240);
});

it('lets owners and admins set anyone\'s capacity, a member only their own, a guest nobody\'s; an outsider is 404', function () {
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32])->assertOk();
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member2']}"), ['hours_per_week' => 32])->assertForbidden();
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 169])->assertUnprocessable();

    $this->actingAs(Api::user($this->t['admin']));
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member2']}"), ['hours_per_week' => 20])->assertOk();
    $this->putJson(Api::url($this->ws, 'capacity/not-a-member'), ['hours_per_week' => 20])->assertNotFound();

    $this->actingAs(Api::user($this->t['guest']));
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['guest']}"), ['hours_per_week' => 20])->assertForbidden();
    // A guest cannot probe who is a member.
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 20])->assertNotFound();

    $this->actingAs(Api::user($this->t['owner']));
    $data = wlGet($this);
    expect(wlRow($data, $this->t['member'])['hours_per_week'])->toBe(32)
        ->and(wlRow($data, $this->t['member2'])['hours_per_week'])->toBe(20)
        ->and(wlRow($data, $this->t['admin'])['hours_per_week'])->toBe(40);
});

it('keeps an all-digit ventSSO sub a string (PHP would make it an integer key)', function () {
    $digits = (string) random_int(100000, 999999);
    Tenancy::profile($digits);
    Tenancy::join($this->ws, $digits, 'member');
    wlTask($this, ['title' => 'For the digits', 'assignee_sub' => $digits, 'due_on' => '2026-12-02']);
    $this->putJson(Api::url($this->ws, "capacity/{$digits}"), ['hours_per_week' => 20])->assertForbidden();
    $this->actingAs(Api::user($this->t['owner']));
    $this->putJson(Api::url($this->ws, "capacity/{$digits}"), ['hours_per_week' => 20])->assertOk();

    $row = wlRow(wlGet($this), $digits);
    expect($row['sub'])->toBe($digits)
        ->and($row['hours_per_week'])->toBe(20)
        ->and($row['cells'][0]['count'])->toBe(1);
});

it('M6.10 (Figma 154:25930): spreads load and capacity over the person\'s own working days', function () {
    // Mon–Thu, 32 h: a Mon–Fri task lands on four days only, and a Friday off costs nothing.
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32, 'working_days' => [1, 2, 3, 4]])
        ->assertOk()->assertJsonPath('data.working_days', [1, 2, 3, 4]);
    wlTask($this, ['title' => 'Four-day week', 'assignee_sub' => $this->t['member'], 'start_on' => '2026-11-30', 'due_on' => '2026-12-04'], 480);
    DB::table('user_out_of_office')->insert(['sub' => $this->t['member'], 'starts_on' => '2026-12-11', 'ends_on' => '2026-12-11', 'created_at' => now(), 'updated_at' => now()]);

    $row = wlRow(wlGet($this), $this->t['member']);

    expect($row['working_days'])->toBe([1, 2, 3, 4])
        ->and($row['cells'][0]['minutes'])->toBe(480)
        ->and($row['cells'][0]['capacity_minutes'])->toBe(32 * 60)
        ->and($row['cells'][1]['capacity_minutes'])->toBe(32 * 60)->and($row['cells'][1]['away'])->toBeNull()
        ->and(wlRow(wlGet($this), $this->t['member2'])['working_days'])->toBe([1, 2, 3, 4, 5]);

    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32, 'working_days' => []])->assertUnprocessable();
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32, 'working_days' => [0, 8]])->assertUnprocessable();
    // Hours alone keep the days as they were.
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 24])->assertOk()->assertJsonPath('data.working_days', [1, 2, 3, 4]);
});

it('M6.13 (H54 (3)): keeps an optional weekly task limit per person — empty means no signal', function () {
    // No limit by default: the row says so, and today's behaviour stays.
    expect(wlRow(wlGet($this), $this->t['member'])['task_limit'])->toBeNull();

    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 40, 'task_limit' => 5])
        ->assertOk()->assertJsonPath('data.task_limit', 5)->assertJsonPath('data.hours_per_week', 40);
    expect(wlRow(wlGet($this), $this->t['member'])['task_limit'])->toBe(5)
        ->and(wlRow(wlGet($this), $this->t['member2'])['task_limit'])->toBeNull();

    // Absent: unchanged (as the working days); null: cleared.
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32])->assertOk()->assertJsonPath('data.task_limit', 5);
    $audit = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'member.capacity_set')->orderByDesc('created_at')->orderByDesc('id')->first());
    expect(json_decode((string) $audit->after, true))->toMatchArray(['task_limit' => 5]);
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32, 'task_limit' => null])->assertOk()->assertJsonPath('data.task_limit', null);
    expect(wlRow(wlGet($this), $this->t['member'])['task_limit'])->toBeNull();

    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32, 'task_limit' => 0])->assertUnprocessable();
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32, 'task_limit' => 1000])->assertUnprocessable();
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member']}"), ['hours_per_week' => 32, 'task_limit' => 'many'])->assertUnprocessable();

    // The same role rules as the hours: a member cannot set someone else's limit.
    $this->putJson(Api::url($this->ws, "capacity/{$this->t['member2']}"), ['hours_per_week' => 40, 'task_limit' => 3])->assertForbidden();
});
