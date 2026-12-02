<?php

declare(strict_types=1);

use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Notifications\Application\Actions\SendTaskReminders;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.2 part A (spec 23.2; Figma 138:18615, 138:18792, 138:19620, 139:19635, 139:19947):
 * task types and the approval decision, date ranges, duplicate and follow-up, reminders, covers.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-26 10:00:00 UTC'));
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->pluck('id', 'name')->all();
    $this->todo = $this->sections['To do'];
});

function lvTask(object $test, array $body): array
{
    return $test->postJson(Api::url($test->ws, 'tasks'), ['project_id' => $test->project['id'], 'section_id' => $test->todo, ...$body], Api::key())->assertCreated()->json('data');
}

function lvGet(object $test, string $id): array
{
    return $test->getJson(Api::url($test->ws, "tasks/{$id}"))->assertOk()->json('data');
}

function lvInScope(object $test, Closure $read): mixed
{
    return Api::inScope($test->ws, $test->t['owner'], $read);
}

/** The scheduler's run, on the test's own connection (the owner connection cannot see its transaction). */
function lvRemind(object $test, string $at): int
{
    return lvInScope($test, fn () => app(SendTaskReminders::class)->run(DB::connection(), new DateTimeImmutable($at)));
}

function lvInbox(object $test, string $as): array
{
    app(DrainOutbox::class)->handle(500);
    $test->actingAs(Api::user($as));

    return $test->getJson('/api/v1/me/inbox')->assertOk()->json('items');
}

describe('task types — T2, T3', function () {
    it('creates a milestone and an approval (waiting for a decision); the board carries the type', function () {
        $milestone = lvTask($this, ['title' => 'Beta', 'type' => 'milestone']);
        $approval = lvTask($this, ['title' => 'Sign off', 'type' => 'approval']);

        expect([$milestone['type'], $milestone['approval_status']])->toBe(['milestone', null])
            ->and([$approval['type'], $approval['approval_status']])->toBe(['approval', 'pending']);
        $board = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))->keyBy('id');
        expect($board[$milestone['id']]['type'])->toBe('milestone')->and($board[$approval['id']]['approval_status'])->toBe('pending');
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'type' => 'epic'], Api::key())->assertStatus(422)->assertJsonValidationErrors(['type']);
    });

    it('converts task → milestone → approval → task with If-Match, and one Undo puts the type back', function () {
        $task = lvTask($this, ['title' => 'Beta']);

        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'milestone'], Api::ifMatch(9))
            ->assertStatus(409)->assertJsonPath('current.type', 'task');
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'milestone'])->assertStatus(428);
        $m = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'milestone'], Api::ifMatch(1))->assertOk();
        expect($m->json('data.type'))->toBe('milestone')->and($m->json('undo_token'))->toBeString();

        $a = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'approval'], Api::ifMatch(2))->assertOk();
        expect([$a->json('data.type'), $a->json('data.approval_status')])->toBe(['approval', 'pending']);
        $back = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'task'], Api::ifMatch(3))->assertOk();
        expect($back->json('data.approval_status'))->toBeNull();

        $this->postJson('/api/v1/undo/'.$back->json('undo_token'))->assertOk();
        expect(lvGet($this, $task['id']))->toMatchArray(['type' => 'approval', 'approval_status' => 'pending']);
        // The history of the conversion stays in the activity.
        expect(lvInScope($this, fn () => DB::table('activities')->where('task_id', $task['id'])->where('kind', 'converted')->count()))->toBe(4);
    });

    it('turns a task into a subtask of a task in the same project and back; Undo returns it to its section and place', function () {
        $parent = lvTask($this, ['title' => 'Parent']);
        $child = lvTask($this, ['title' => 'Child']);
        lvTask($this, ['title' => 'After']);
        $placeBefore = lvInScope($this, fn () => DB::table('project_tasks')->where('task_id', $child['id'])->first(['section_id', 'position']));

        $sub = $this->postJson(Api::url($this->ws, "tasks/{$child['id']}/convert"), ['to' => 'subtask', 'parent_id' => $parent['id']], Api::ifMatch(1))->assertOk();
        expect($sub->json('data.parent_id'))->toBe($parent['id'])->and($sub->json('data.projects'))->toBe([]);
        expect(collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))->pluck('id'))->not->toContain($child['id']);
        expect(collect($this->getJson(Api::url($this->ws, "tasks/{$parent['id']}/subtasks"))->json('data'))->pluck('id')->all())->toBe([$child['id']]);

        $this->postJson('/api/v1/undo/'.$sub->json('undo_token'))->assertOk();
        $placeAfter = lvInScope($this, fn () => DB::table('project_tasks')->where('task_id', $child['id'])->first(['section_id', 'position']));
        expect(lvGet($this, $child['id'])['parent_id'])->toBeNull()->and((array) $placeAfter)->toBe((array) $placeBefore);

        // A subtask becomes a task in its parent's project.
        $s = lvTask($this, ['title' => 'Sub', 'project_id' => null, 'section_id' => null, 'parent_id' => $parent['id']]);
        $top = $this->postJson(Api::url($this->ws, "tasks/{$s['id']}/convert"), ['to' => 'task'], Api::ifMatch(1))->assertOk();
        expect($top->json('data.parent_id'))->toBeNull()->and($top->json('data.projects.0.project_id'))->toBe($this->project['id']);
    });

    it('refuses a parent outside the task\'s projects, inside its own subtree, or one the user cannot see', function () {
        $task = lvTask($this, ['title' => 'Task']);
        $grandchild = lvTask($this, ['title' => 'Under', 'project_id' => null, 'section_id' => null, 'parent_id' => $task['id']]);
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'], Api::key())->json('data');
        $foreign = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Elsewhere', 'project_id' => $other['id']], Api::key())->json('data');

        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'subtask', 'parent_id' => $foreign['id']], Api::ifMatch(1))
            ->assertStatus(422)->assertJsonPath('code', 'parent_not_shared');
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'subtask', 'parent_id' => $grandchild['id']], Api::ifMatch(1))
            ->assertStatus(422)->assertJsonPath('code', 'parent_in_subtree');
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'subtask'], Api::ifMatch(1))->assertStatus(422)->assertJsonValidationErrors(['parent_id']);

        $this->actingAs(Api::user($this->t['owner']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/convert"), ['to' => 'subtask', 'parent_id' => $hidden['id']], Api::ifMatch(1))->assertNotFound();
    });

    it('lets only the assignee decide an approval; Approve completes it, the others keep it open; the requester hears it', function () {
        $approval = lvTask($this, ['title' => 'Sign off copy', 'type' => 'approval', 'assignee_sub' => $this->t['member2']]);

        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(1))->assertForbidden();
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(7))->assertStatus(409);
        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'maybe'], Api::ifMatch(1))->assertStatus(422);

        $changes = $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'changes_requested', 'comment' => 'Shorter, please.'], Api::ifMatch(1))->assertOk();
        expect([$changes->json('data.approval_status'), $changes->json('data.completed')])->toBe(['changes_requested', false]);
        $rejected = $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'rejected'], Api::ifMatch(2))->assertOk();
        expect([$rejected->json('data.approval_status'), $rejected->json('data.completed')])->toBe(['rejected', false]);
        $approved = $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(3))->assertOk();
        expect([$approved->json('data.approval_status'), $approved->json('data.completed')])->toBe(['approved', true]);

        $lines = lvInScope($this, fn () => DB::table('activities')->where('task_id', $approval['id'])->where('kind', 'approval')->orderBy('created_at')->orderBy('id')->pluck('data')->map(fn ($d) => json_decode((string) $d, true)['after'])->all());
        expect(collect($lines)->map(fn ($l) => [$l['approval_status'], $l['comment'] ?? null])->all())
            ->toEqualCanonicalizing([['changes_requested', 'Shorter, please.'], ['rejected', null], ['approved', null]]);
        $kinds = collect(lvInbox($this, $this->t['member']))->pluck('kind')->all();
        expect($kinds)->toContain('approval_approved', 'approval_rejected', 'approval_changes_requested')->not->toContain('completed');

        // A plain task has no decision.
        $this->actingAs(Api::user($this->t['member']));
        $plain = lvTask($this, ['title' => 'Plain', 'assignee_sub' => $this->t['member']]);
        $this->postJson(Api::url($this->ws, "tasks/{$plain['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(1))->assertStatus(422)->assertJsonPath('code', 'not_an_approval');
    });
});

describe('approvals everywhere — M6.10 (Figma 153:25694)', function () {
    it('keeps who decided, when and why; one Undo (60 s) puts the approval back to waiting and open', function () {
        $approval = lvTask($this, ['title' => 'Brand guide v2', 'type' => 'approval', 'assignee_sub' => $this->t['member2']]);
        $this->actingAs(Api::user($this->t['member2']));

        $approved = $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'approved', 'comment' => 'Looks good'], Api::ifMatch(1))->assertOk();
        expect($approved->json('data'))->toMatchArray(['approval_status' => 'approved', 'completed' => true, 'approval_decided_by' => $this->t['member2'], 'approval_comment' => 'Looks good'])
            ->and($approved->json('data.approval_decided_at'))->toBe('2026-11-26T10:00:00Z')
            ->and($approved->json('undo_token'))->toBeString();

        $this->postJson('/api/v1/undo/'.$approved->json('undo_token'))->assertOk();
        expect(lvGet($this, $approval['id']))->toMatchArray(['approval_status' => 'pending', 'completed' => false, 'approval_decided_by' => null, 'approval_comment' => null, 'version' => 3]);
        // Taking a decision back tells the requester nothing new.
        expect(collect(lvInbox($this, $this->t['member']))->pluck('kind')->all())->not->toContain('approval_pending');

        // Changed by someone since: the Undo is refused (409), nothing is overwritten.
        $this->actingAs(Api::user($this->t['member2']));
        $rejected = $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'rejected', 'comment' => 'Out of scope'], Api::ifMatch(3))->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $this->patchJson(Api::url($this->ws, "tasks/{$approval['id']}"), ['title' => 'Brand guide v3'], Api::ifMatch(4))->assertOk();
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson('/api/v1/undo/'.$rejected->json('undo_token'))->assertStatus(409);
        expect(lvGet($this, $approval['id'])['approval_status'])->toBe('rejected');
    });

    it('lets the requester (or an editor) ask again after changes or a rejection; the assignee hears it', function () {
        $approval = lvTask($this, ['title' => 'Brand guide v2', 'type' => 'approval', 'assignee_sub' => $this->t['member2']]);
        $url = Api::url($this->ws, "tasks/{$approval['id']}/approval/ask-again");
        // Nothing decided yet: nothing to ask again.
        $this->postJson($url, [], Api::ifMatch(1))->assertStatus(422)->assertJsonPath('code', 'approval_not_decided');

        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'changes_requested', 'comment' => 'Fix the hero crop'], Api::ifMatch(1))->assertOk();
        $this->postJson($url, [], Api::ifMatch(2))->assertForbidden(); // the one asked does not ask themself

        $this->actingAs(Api::user($this->t['member']));
        $this->postJson($url, [], Api::ifMatch(1))->assertStatus(409);
        $again = $this->postJson($url, [], Api::ifMatch(2))->assertOk();
        expect($again->json('data'))->toMatchArray(['approval_status' => 'pending', 'completed' => false, 'approval_decided_by' => null, 'approval_comment' => null]);

        $lines = collect(lvInbox($this, $this->t['member2']))->where('task.id', $approval['id'])->where('kind', 'assigned');
        expect($lines)->toHaveCount(2); // asked when it was created, and asked again
    });

    it('shows a rejected approval in the requester\'s My Day with the reason; the assignee sees who asked', function () {
        $approval = lvTask($this, ['title' => 'Brand guide v2', 'type' => 'approval', 'assignee_sub' => $this->t['member2'], 'due_on' => '2026-11-27']);
        $this->actingAs(Api::user($this->t['member2']));
        $day = $this->getJson('/api/v1/me/day?workspace=all')->assertOk()->json();
        $row = collect($day['blocks']['next'])->firstWhere('id', $approval['id']);
        expect($row['approval_status'])->toBe('pending')->and($day['people'][$this->t['member']] ?? null)->toBeString();

        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'rejected', 'comment' => 'Out of scope this quarter'], Api::ifMatch(1))->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $mine = $this->getJson('/api/v1/me/day?workspace=all')->assertOk()->json();
        $row = collect($mine['blocks']['next'])->firstWhere('id', $approval['id']);
        expect($row)->not->toBeNull()
            ->and($row)->toMatchArray(['approval_status' => 'rejected', 'approval_comment' => 'Out of scope this quarter', 'approval_decided_by' => $this->t['member2']])
            ->and($mine['people'][$this->t['member2']] ?? null)->toBeString();

        // Approved or waiting ones stay with the one asked only.
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "tasks/{$approval['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(2))->assertOk();
        $this->actingAs(Api::user($this->t['member']));
        $after = $this->getJson('/api/v1/me/day?workspace=all')->assertOk()->json();
        expect(collect($after['blocks'])->flatten(1)->pluck('id')->all())->not->toContain($approval['id']);
    });

    it('gives the Inbox line of an approval request what the inline decision needs, never for a task one cannot see', function () {
        $note = fn (string $text) => ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]]];
        $approval = lvTask($this, ['title' => 'Brand guide v2', 'type' => 'approval', 'assignee_sub' => $this->t['member2']]);
        $this->patchJson(Api::url($this->ws, "tasks/{$approval['id']}"), $note('Logo spacing fixed, please check page 4.'), Api::ifMatchDescription(1, 1))->assertOk();
        $line = collect(lvInbox($this, $this->t['member2']))->firstWhere('task.id', $approval['id']);
        expect($line['kind'])->toBe('assigned')
            ->and($line['task'])->toMatchArray(['type' => 'approval', 'approval_status' => 'pending', 'version' => 2, 'assignee_sub' => $this->t['member2'], 'note' => 'Logo spacing fixed, please check page 4.']);

        $this->actingAs(Api::user($this->t['member']));
        $plain = lvTask($this, ['title' => 'Plain', 'assignee_sub' => $this->t['member2']]);
        $this->patchJson(Api::url($this->ws, "tasks/{$plain['id']}"), $note('Not a note'), Api::ifMatchDescription(1, 1))->assertOk();
        $line = collect(lvInbox($this, $this->t['member2']))->firstWhere('task.id', $plain['id']);
        expect($line['task']['type'])->toBe('task')->and($line['task']['note'] ?? null)->toBeNull();
    });
});

describe('date ranges — T4', function () {
    it('refuses a start after the due date; moving the due date before the start clears the start', function () {
        $task = lvTask($this, ['title' => 'Range', 'start_on' => '2026-12-01', 'due_on' => '2026-12-05']);
        expect([$task['start_on'], $task['due_on']])->toBe(['2026-12-01', '2026-12-05']);

        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Bad', 'start_on' => '2026-12-06', 'due_on' => '2026-12-05'], Api::key())
            ->assertStatus(422)->assertJsonPath('code', 'start_after_due');
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['start_on' => '2026-12-09'], Api::ifMatch(1))->assertStatus(422)->assertJsonPath('code', 'start_after_due');
        $moved = $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['due_on' => '2026-11-30'], Api::ifMatch(1))->assertOk();
        expect([$moved->json('data.start_on'), $moved->json('data.due_on')])->toBe([null, '2026-11-30']);

        // The database refuses it too (rows written before the rule are left as they were: NOT VALID).
        expect(fn () => lvInScope($this, fn () => DB::table('tasks')->where('id', $task['id'])->update(['start_on' => '2026-12-31'])))->toThrow(QueryException::class);
    });

    it('creates a range from quick add ("márc 3–7") and tells the client the range on parse', function () {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['locale' => 'hu']);
        $task = $this->postJson(Api::url($this->ws, 'quick-add'), ['text' => 'Kiállítás márc 3–7'], Api::key())->assertCreated()->json('data');
        expect([$task['title'], $task['start_on'], $task['due_on']])->toBe(['Kiállítás', '2027-03-03', '2027-03-07']);
        $this->postJson(Api::url($this->ws, 'quick-add/parse'), ['text' => 'Offsite Mar 3-7'])->assertOk()
            ->assertJsonPath('data.tokens.0.range_start', '2027-03-03')->assertJsonPath('data.tokens.0.value', '2027-03-07');
    });

    it('compares a start with a timed due date on the day it has where the user is', function (string $zone, string $dueAt, int $status) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Timed', 'start_on' => '2026-12-05', 'due_at' => $dueAt], Api::key())->assertStatus($status);
    })->with([
        'Budapest: 00:30 local on the 5th' => ['Europe/Budapest', '2026-12-04T23:30:00Z', 201],
        'UTC: still the 4th' => ['UTC', '2026-12-04T23:30:00Z', 422],
        'Mexico City: the 4th there' => ['America/Mexico_City', '2026-12-05T05:30:00Z', 422],
    ]);
});

describe('duplicate and follow-up — T1', function () {
    it('copies what was chosen, places the copy after the original, makes the copier its author; Undo trashes the copy', function () {
        $original = lvTask($this, ['title' => 'Design pricing', 'assignee_sub' => $this->t['member2'], 'start_on' => '2026-12-01', 'due_on' => '2026-12-05', 'priority' => 'high',
            'description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Three tiers.']]]]]]);
        lvTask($this, ['title' => 'Next']);
        lvTask($this, ['title' => 'Sub A', 'project_id' => null, 'section_id' => null, 'parent_id' => $original['id']]);
        $label = $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'Design', 'color' => 'task'], Api::key())->json('data.id');
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/labels"), ['label_ids' => [$label]])->assertOk();

        $this->actingAs(Api::user($this->t['admin']));
        $copy = $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/duplicate"), [
            'title' => 'Design pricing (copy)',
            'include' => ['description' => true, 'subtasks' => true, 'assignee' => false, 'dates' => true, 'labels' => true, 'followers' => false, 'projects' => true],
        ], Api::key())->assertCreated();

        $data = $copy->json('data');
        expect($data)->toMatchArray(['title' => 'Design pricing (copy)', 'assignee_sub' => null, 'start_on' => '2026-12-01', 'due_on' => '2026-12-05', 'priority' => 'high', 'created_by' => $this->t['admin']])
            ->and($data['description'])->toBe($original['description'] ?? lvGet($this, $original['id'])['description'])
            ->and($data['subtasks']['total'])->toBe(1)
            ->and($copy->json('undo_token'))->toBeString();
        expect(collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))->where('section_id', $this->todo)->pluck('title')->values()->all())
            ->toBe(['Drag me to In progress', 'Add your first real task', 'Design pricing', 'Design pricing (copy)', 'Next']);
        expect(lvInScope($this, fn () => DB::table('task_labels')->where('task_id', $data['id'])->pluck('label_id')->map(fn ($l) => trim((string) $l))->all()))->toBe([$label])
            ->and(lvInScope($this, fn () => DB::table('task_followers')->where('task_id', $data['id'])->pluck('sub')->all()))->toBe([$this->t['admin']]);

        $this->postJson('/api/v1/undo/'.$copy->json('undo_token'))->assertOk();
        $this->getJson(Api::url($this->ws, "tasks/{$data['id']}"))->assertNotFound();
        $this->getJson(Api::url($this->ws, "tasks/{$original['id']}"))->assertOk();
    });

    it('copies only the title by default; a viewer may not duplicate, a stranger gets 404', function () {
        $original = lvTask($this, ['title' => 'Plain', 'due_on' => '2026-12-05', 'assignee_sub' => $this->t['member']]);
        $copy = $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/duplicate"), ['title' => 'Plain 2'], Api::key())->assertCreated()->json('data');
        expect([$copy['due_on'], $copy['assignee_sub'], $copy['type']])->toBe([null, null, 'task']);

        Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['guest'], 'viewer');
        $this->actingAs(Api::user($this->t['guest']));
        $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/duplicate"), ['title' => 'x'], Api::key())->assertForbidden();
        $this->actingAs(Api::user($this->t['owner']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "tasks/{$hidden['id']}/duplicate"), ['title' => 'x'], Api::key())->assertNotFound();
    });

    it('creates a follow-up in a chosen project with its own assignee and date, linked both ways; it may complete the original', function () {
        $original = lvTask($this, ['title' => 'Pricing page']);
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Feedback', 'template' => 'kanban'], Api::key())->json('data');

        $follow = $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/follow-up"), [
            'title' => 'Follow up: pricing feedback', 'assignee_sub' => $this->t['member2'], 'due_on' => '2026-11-30', 'project_id' => $other['id'], 'complete_original' => true,
        ], Api::key() + Api::ifMatch(1))->assertCreated()->json('data');

        expect($follow)->toMatchArray(['title' => 'Follow up: pricing feedback', 'assignee_sub' => $this->t['member2'], 'due_on' => '2026-11-30', 'follow_up_of' => $original['id']])
            ->and($follow['follow_up'])->toBe(['id' => $original['id'], 'title' => 'Pricing page'])
            ->and($follow['projects'][0]['project_id'])->toBe($other['id'])
            ->and(lvGet($this, $original['id'])['completed'])->toBeTrue();
        expect(lvInScope($this, fn () => DB::table('activities')->where('task_id', $original['id'])->where('kind', 'follow_up_created')->exists()))->toBeTrue()
            ->and(lvInScope($this, fn () => DB::table('activities')->where('task_id', $follow['id'])->where('kind', 'follow_up_of')->exists()))->toBeTrue();

        // Completing the original asks for its version (rule 7).
        $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/follow-up"), ['title' => 'Again', 'complete_original' => true], Api::key() + Api::ifMatch(1))->assertStatus(409);
    });

    it('shows a follow-up of a task the viewer cannot see without its title', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data');
        $follow = $this->postJson(Api::url($this->ws, "tasks/{$hidden['id']}/follow-up"), ['title' => 'Public follow-up', 'project_id' => $this->project['id']], Api::key())->assertCreated()->json('data');

        $this->actingAs(Api::user($this->t['member']));
        expect(lvGet($this, $follow['id'])['follow_up'])->toBe(['id' => null, 'title' => null]);
    });
});

describe('reminders — T8', function () {
    it('keeps reminders personal: mine are listed with the task, nobody else\'s; Undo brings a deleted one back', function (string $zone, string $local, string $utc) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        $task = lvTask($this, ['title' => 'Remind me']);

        $reminder = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/reminders"), ['remind_at' => $local], Api::key())->assertCreated()->json('data');
        expect($reminder)->toMatchArray(['remind_at' => $utc, 'state' => 'pending', 'auto' => false]);
        expect(lvGet($this, $task['id'])['reminders'])->toHaveCount(1);
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/reminders"), ['remind_at' => '2026-11-25T09:00:00Z'], Api::key())->assertStatus(422);

        $this->actingAs(Api::user($this->t['owner']));
        expect(lvGet($this, $task['id'])['reminders'])->toBe([]);
        $this->getJson(Api::url($this->ws, "tasks/{$task['id']}/reminders"))->assertOk()->assertJsonPath('data', []);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}/reminders/{$reminder['id']}"), ['state' => 'done'])->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/reminders/{$reminder['id']}"))->assertNotFound();

        $this->actingAs(Api::user($this->t['member']));
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}/reminders/{$reminder['id']}"), ['state' => 'dismissed'])->assertOk()->assertJsonPath('data.state', 'dismissed');
        $undo = $this->deleteJson(Api::url($this->ws, "tasks/{$task['id']}/reminders/{$reminder['id']}"))->assertOk()->json('undo_token');
        $this->getJson(Api::url($this->ws, "tasks/{$task['id']}/reminders"))->assertJsonPath('data', []);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect(lvInScope($this, fn () => DB::table('task_reminders')->where('id', $reminder['id'])->value('state')))->toBe('dismissed');
    })->with([
        'Europe/Budapest' => ['Europe/Budapest', '2026-11-27T09:00:00+01:00', '2026-11-27T08:00:00Z'],
        'UTC' => ['UTC', '2026-11-27T09:00:00Z', '2026-11-27T09:00:00Z'],
        'America/Mexico_City' => ['America/Mexico_City', '2026-11-27T09:00:00-06:00', '2026-11-27T15:00:00Z'],
    ]);

    it('tells the owner in the Inbox when the time comes, once; not a done, dismissed or no longer visible one', function () {
        $task = lvTask($this, ['title' => 'Call the printer']);
        $other = lvTask($this, ['title' => 'Dismissed one']);
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/reminders"), ['remind_at' => '2026-11-26T10:30:00Z'], Api::key())->assertCreated();
        $dismissed = $this->postJson(Api::url($this->ws, "tasks/{$other['id']}/reminders"), ['remind_at' => '2026-11-26T10:30:00Z'], Api::key())->json('data.id');
        $this->patchJson(Api::url($this->ws, "tasks/{$other['id']}/reminders/{$dismissed}"), ['state' => 'dismissed'])->assertOk();

        expect(lvRemind($this, ('2026-11-26 10:29:00 UTC')))->toBe(0);
        expect(lvRemind($this, ('2026-11-26 10:31:00 UTC')))->toBe(1);
        expect(lvRemind($this, ('2026-11-26 10:32:00 UTC')))->toBe(0);
        $items = collect(lvInbox($this, $this->t['member']));
        expect($items->pluck('kind')->all())->toBe(['reminder'])->and($items[0]['task']['title'] ?? $items[0]['title'] ?? null)->not->toBeNull();

        // A task in a project the person left is not told about.
        $this->actingAs(Api::user($this->t['owner']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data');
        lvInScope($this, fn () => DB::table('task_reminders')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'task_id' => $hidden['id'], 'sub' => $this->t['member'], 'remind_at' => '2026-11-26 10:40:00+00', 'state' => 'pending', 'auto' => false, 'created_at' => now(), 'updated_at' => now()]));
        expect(lvRemind($this, ('2026-11-26 10:41:00 UTC')))->toBe(0);
    });

    it('adds the automatic "1 day before due" and "on the due date" reminders at 09:00 where the assignee is', function (string $zone, string $dayBefore, string $onDue) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        $this->putJson('/api/v1/me/notification-settings', ['reminders' => ['day_before' => true, 'on_due' => true]])->assertOk();
        $task = lvTask($this, ['title' => 'Due Friday', 'due_on' => '2026-11-28', 'assignee_sub' => $this->t['member']]);
        lvTask($this, ['title' => 'Not mine', 'due_on' => '2026-11-28', 'assignee_sub' => $this->t['member2']]);

        $run = fn (string $at) => lvRemind($this, $at);
        expect($run('2026-11-27 00:00:00 UTC'))->toBe(0);
        expect($run($dayBefore))->toBe(1)->and($run($dayBefore))->toBe(0);
        expect($run($onDue))->toBe(1);
        $auto = lvInScope($this, fn () => DB::table('task_reminders')->where('task_id', $task['id'])->where('auto', true)->count());
        expect($auto)->toBe(2);
    })->with([
        'Europe/Budapest' => ['Europe/Budapest', '2026-11-27 08:01:00 UTC', '2026-11-28 08:01:00 UTC'],
        'UTC' => ['UTC', '2026-11-27 09:01:00 UTC', '2026-11-28 09:01:00 UTC'],
        'America/Mexico_City' => ['America/Mexico_City', '2026-11-27 15:01:00 UTC', '2026-11-28 15:01:00 UTC'],
    ]);
});

describe('cover image — T7', function () {
    beforeEach(function () {
        $this->storage = new FakeFileStorage;
        app()->instance(FileStorage::class, $this->storage);
    });

    function lvFile(object $test, string $taskId, array $overrides = []): string
    {
        $id = (string) Str::ulid();
        lvInScope($test, fn () => DB::table('files')->insert([
            'id' => $id, 'workspace_id' => $test->ws['id'], 'task_id' => $taskId, 'uploaded_by' => $test->t['member'], 'name' => 'hero.png', 'mime' => 'image/png', 'bytes' => 10,
            'storage_key' => "{$test->ws['id']}/{$taskId}/{$id}", 'upload_status' => 'complete', 'scan_status' => 'clean', 'thumbnail_key' => "{$test->ws['id']}/{$taskId}/{$id}.thumb.jpg",
            'created_at' => now(), 'updated_at' => now(), ...$overrides,
        ]));
        $test->storage->put("{$test->ws['id']}/{$taskId}/{$id}.thumb.jpg", 'jpeg', 'image/jpeg');

        return $id;
    }

    it('takes only a clean image of the task itself with a thumbnail; the board shows the thumbnail', function () {
        $task = lvTask($this, ['title' => 'Hero']);
        $other = lvTask($this, ['title' => 'Other']);
        $clean = lvFile($this, $task['id']);

        foreach ([lvFile($this, $task['id'], ['scan_status' => 'pending']), lvFile($this, $task['id'], ['scan_status' => 'unscanned']), lvFile($this, $task['id'], ['mime' => 'application/pdf', 'thumbnail_key' => null]), lvFile($this, $other['id'])] as $bad) {
            $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['cover_file_id' => $bad], Api::ifMatch(1))->assertStatus(422)->assertJsonPath('code', 'cover_not_allowed');
        }
        $set = $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['cover_file_id' => $clean], Api::ifMatch(1))->assertOk();
        expect($set->json('data.cover_file_id'))->toBe($clean);

        $card = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))->firstWhere('id', $task['id']);
        expect($card['cover']['name'])->toBe('hero.png')->and($card['cover']['url'])->toContain('.thumb.jpg');

        // An infected verdict later: no cover is shown any more.
        lvInScope($this, fn () => DB::table('files')->where('id', $clean)->update(['scan_status' => 'infected']));
        $card = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('data'))->firstWhere('id', $task['id']);
        expect($card['cover'])->toBeNull();
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['cover_file_id' => null], Api::ifMatch(2))->assertOk()->assertJsonPath('data.cover_file_id', null);
    });

    it('stores the "show covers" card setting as a view preference until the card-appearance panel owns it', function () {
        $this->putJson(Api::url($this->ws, "projects/{$this->project['id']}/view-preferences"), ['card' => ['cover' => false]])->assertOk();
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/view-preferences"))->assertJsonPath('data.card.cover', false);
    });
});
