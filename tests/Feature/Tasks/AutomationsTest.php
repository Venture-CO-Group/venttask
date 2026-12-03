<?php

declare(strict_types=1);

use App\Modules\Fields\Domain\Contracts\AutomationFieldWrites;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Platform\Domain\Contracts\CausedEvent;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\VersionConflict;
use App\Modules\Tasks\Application\Actions\PauseAutomationsOfCreator;
use App\Modules\Tasks\Application\Actions\QueueAutomations;
use App\Modules\Tasks\Application\Actions\RunAutomation;
use App\Modules\Tasks\Domain\Events\TaskChanged;
use App\Modules\Tenancy\Domain\Events\MemberLeft;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.8 (ADR-0022, Figma 167:26630): project automations — the project admin manages rules (others
 * read), a rule runs from the outbox as its creator with rights checked at run time (rule 2), through
 * the existing Actions (If-Match), once per (rule, event), never on an import's event (rule 8), with
 * loop protection (own change, depth ≤ 3, 100 runs / minute) and a 30-day run log.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    // member2 creates the project (its admin); member edits in it; guest sees it as a viewer.
    $this->actingAs(Api::user($this->t['member2']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = array_column($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'), 'id');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'viewer');
});

function auRule(object $test, array $body = [], string $as = 'member2'): TestResponse
{
    $test->actingAs(Api::user($test->t[$as]));

    return $test->postJson(Api::url($test->ws, "projects/{$test->project['id']}/automations"), [...[
        'name' => 'Done → mark complete',
        'trigger' => ['type' => 'task.moved_to_section', 'section_id' => $test->sections[1]],
        'conditions' => [],
        'actions' => [['type' => 'complete']],
    ], ...$body], Api::key());
}

function auTask(object $test, string $title = 'Hero copy', string $as = 'member'): array
{
    $test->actingAs(Api::user($test->t[$as]));

    return $test->postJson(Api::url($test->ws, 'tasks'), ['title' => $title, 'project_id' => $test->project['id'], 'section_id' => $test->sections[0]], Api::key())->json('data');
}

function auMove(object $test, string $taskId, int $section, string $as = 'member'): void
{
    $test->actingAs(Api::user($test->t[$as]));
    $test->postJson(Api::url($test->ws, "tasks/{$taskId}/move"), ['project_id' => $test->project['id'], 'section_id' => $test->sections[$section]])->assertOk();
}

/**
 * The outbox drain, then every queued run (the `automations` queue) — again while runs write new
 * events: a chain settles here as it would across the queue.
 */
function auDrain(object $test): void
{
    for ($i = 0; $i < 12; $i++) {
        app(DrainOutbox::class)->handle(500);
        $queued = Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('automation_runs')->where('status', 'queued')->orderBy('id')->pluck('id')->all());
        if ($queued === []) {
            return;
        }
        foreach ($queued as $id) {
            app(RunAutomation::class)->handle($test->ws['id'], (string) $id);
        }
    }
}

/** @return list<object> */
function auRuns(object $test, ?string $ruleId = null): array
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('automation_runs')->when($ruleId !== null, fn ($q) => $q->where('rule_id', $ruleId))->orderBy('id')->get()->all());
}

function auRow(object $test, string $id): object
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('automation_rules')->where('id', $id)->first());
}

function auSectionOf(object $test, string $taskId): string
{
    return (string) Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('project_tasks')->where('task_id', $taskId)->value('section_id'));
}

/** @return list<object> */
function auInbox(object $test, string $sub, string $kind): array
{
    return Api::inScope($test->ws, $test->t['owner'], fn () => DB::table('notifications')->where('sub', $sub)->where('kind', $kind)->get()->all());
}

describe('managing rules — the project admin manages, everyone who sees the project reads', function () {
    it('creates a rule that runs as its creator and lists it to every viewer of the project', function () {
        $res = auRule($this)->assertCreated();
        expect($res->json('data.name'))->toBe('Done → mark complete')
            ->and($res->json('data.status'))->toBe('active')
            ->and($res->json('data.schema_version'))->toBe(1)
            ->and($res->json('data.created_by.sub'))->toBe($this->t['member2'])
            ->and($res->json('data.trigger'))->toBe(['type' => 'task.moved_to_section', 'section_id' => $this->sections[1]]);

        foreach (['member' => false, 'guest' => false, 'member2' => true, 'owner' => true] as $who => $manage) {
            $this->actingAs(Api::user($this->t[$who]));
            $list = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/automations"))->assertOk();
            expect($list->json('data.rules'))->toHaveCount(1)
                ->and($list->json('data.can_manage'))->toBe($manage)
                ->and($list->json('data.limits'))->toBe(['conditions' => 5, 'actions' => 5]);
            $this->get("/w/{$this->ws['slug']}/p/{$this->project['id']}/automations")->assertOk();
        }
    });

    it('refuses editors and viewers (403) and answers 404 to who cannot see the project', function () {
        $id = (string) auRule($this)->json('data.id');
        foreach (['member', 'guest'] as $who) {
            auRule($this, [], $who)->assertForbidden();
            $this->patchJson(Api::url($this->ws, "automations/{$id}"), ['name' => 'X'], Api::ifMatch(1))->assertForbidden();
            $this->putJson(Api::url($this->ws, "automations/{$id}/enabled"), ['enabled' => false], Api::ifMatch(1))->assertForbidden();
            $this->postJson(Api::url($this->ws, "automations/{$id}/resume"))->assertForbidden();
            $this->postJson(Api::url($this->ws, "automations/{$id}/duplicate"), ['name' => 'Copy'], Api::key())->assertForbidden();
            $this->deleteJson(Api::url($this->ws, "automations/{$id}"))->assertForbidden();
        }
        // admin of the workspace (not on the private project — but a workspace admin administers every project).
        $this->actingAs(Api::user($this->t['admin']));
        $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/automations"))->assertOk()->assertJsonPath('data.can_manage', true);

        $other = Api::team('Bravo');
        $this->actingAs(Api::user($other['owner']));
        $this->getJson(Api::url($other['ws'], "projects/{$this->project['id']}/automations"))->assertNotFound();
        $this->patchJson(Api::url($other['ws'], "automations/{$id}"), ['name' => 'X'], Api::ifMatch(1))->assertNotFound();
        $this->get("/w/{$other['ws']['slug']}/p/{$this->project['id']}/automations")->assertNotFound();
    });

    it('validates the rule JSON on save, naming the offending path (422)', function (array $body, string $path) {
        auRule($this, $body)->assertUnprocessable()->assertJsonValidationErrors([$path]);
    })->with([
        'unknown trigger' => [['trigger' => ['type' => 'task.exploded']], 'trigger.type'],
        'moved without a section' => [['trigger' => ['type' => 'task.moved_to_section']], 'trigger.section_id'],
        'unknown action' => [['actions' => [['type' => 'webhook']]], 'actions.0.type'],
        'action without its value' => [['actions' => [['type' => 'assign']]], 'actions.0.sub'],
        'six actions' => [['actions' => array_fill(0, 6, ['type' => 'complete'])], 'actions'],
        'six conditions' => [['conditions' => array_fill(0, 6, ['field' => 'priority', 'op' => 'is', 'value' => 'high'])], 'conditions'],
        'condition without a value' => [['conditions' => [['field' => 'priority', 'op' => 'is']]], 'conditions.0.value'],
        'no actions' => [['actions' => []], 'actions'],
        'empty name' => [['name' => '  '], 'name'],
        'comment too long' => [['actions' => [['type' => 'add_comment', 'text' => str_repeat('a', 1001)]]], 'actions.0.text'],
    ]);

    it('refuses a section, label, field or person that is not the project\'s (422)', function () {
        $foreign = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
        $foreignSection = $this->getJson(Api::url($this->ws, "projects/{$foreign['id']}/tasks"))->json('sections.0.id');
        auRule($this, ['trigger' => ['type' => 'task.moved_to_section', 'section_id' => $foreignSection]])->assertUnprocessable()->assertJsonValidationErrors(['refs.sections']);
        auRule($this, ['actions' => [['type' => 'add_label', 'label_id' => (string) Str::ulid()]]])->assertUnprocessable()->assertJsonValidationErrors(['refs.labels']);
        auRule($this, ['actions' => [['type' => 'set_field', 'field' => (string) Str::ulid(), 'value' => 'x']]])->assertUnprocessable()->assertJsonValidationErrors(['refs.fields']);
        // admin is not on the private project: not assignable there (rule 2).
        $outsider = Api::team('Bravo')['owner'];
        auRule($this, ['actions' => [['type' => 'assign', 'sub' => $outsider]]])->assertUnprocessable()->assertJsonValidationErrors(['refs.people']);
    });

    it('edits with If-Match (409 with the rule as it is), and the saver becomes the one it runs as', function () {
        $id = (string) auRule($this)->json('data.id');
        $this->actingAs(Api::user($this->t['owner']));
        $res = $this->patchJson(Api::url($this->ws, "automations/{$id}"), ['name' => 'Renamed', 'conditions' => [['field' => 'priority', 'op' => 'is', 'value' => 'high']]], Api::ifMatch(1))->assertOk();
        expect($res->json('data.name'))->toBe('Renamed')
            ->and($res->json('data.version'))->toBe(2)
            ->and($res->json('data.created_by.sub'))->toBe($this->t['owner'])
            ->and($res->json('data.conditions'))->toEqual([['field' => 'priority', 'op' => 'is', 'value' => 'high']]);
        $this->patchJson(Api::url($this->ws, "automations/{$id}"), ['name' => 'Stale'], Api::ifMatch(1))->assertStatus(409)->assertJsonPath('code', 'version_conflict');
        $this->patchJson(Api::url($this->ws, "automations/{$id}"), ['name' => 'No header'])->assertStatus(428);
    });

    it('switches a rule off and on (If-Match), duplicates it switched off and deletes it with an Undo', function () {
        $id = (string) auRule($this)->json('data.id');
        $this->putJson(Api::url($this->ws, "automations/{$id}/enabled"), ['enabled' => false], Api::ifMatch(1))->assertOk()->assertJsonPath('data.status', 'off');
        $this->putJson(Api::url($this->ws, "automations/{$id}/enabled"), ['enabled' => true], Api::ifMatch(1))->assertStatus(409);

        $this->actingAs(Api::user($this->t['owner']));
        $copy = $this->postJson(Api::url($this->ws, "automations/{$id}/duplicate"), ['name' => 'Copy of rule'], Api::key())->assertCreated();
        expect($copy->json('data.enabled'))->toBeFalse()
            ->and($copy->json('data.created_by.sub'))->toBe($this->t['owner'])
            ->and($copy->json('data.actions'))->toBe([['type' => 'complete']]);

        $undo = (string) $this->deleteJson(Api::url($this->ws, "automations/{$id}"))->assertOk()->json('data.undo_token');
        expect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/automations"))->json('data.rules'))->toHaveCount(1);
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/automations"))->json('data.rules'))->toHaveCount(2);
    });
});

describe('running rules', function () {
    it('"moved to the Done section → complete" completes the task, once, as its creator, and says so on the timeline', function () {
        $ruleId = (string) auRule($this)->json('data.id');
        $task = auTask($this);
        auMove($this, $task['id'], 1);
        auDrain($this);
        auDrain($this); // a second drain changes nothing (one run per event)

        $this->actingAs(Api::user($this->t['member']));
        $now = $this->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->json('data');
        expect($now['completed'])->toBeTrue();
        $runs = auRuns($this, $ruleId);
        expect($runs)->toHaveCount(1)
            ->and($runs[0]->status)->toBe('success')
            ->and($runs[0]->depth)->toBe(1)
            ->and(json_decode((string) $runs[0]->actions, true))->toBe(['complete']);
        $completedBy = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $task['id'])->value('completed_by'));
        expect($completedBy)->toBe($this->t['member2']);
        $timeline = $this->getJson(Api::url($this->ws, "tasks/{$task['id']}/timeline"))->json('items');
        $lines = array_values(array_filter($timeline, fn (array $i): bool => ($i['automation']['name'] ?? null) === 'Done → mark complete'));
        expect($lines)->not->toBeEmpty()
            ->and($lines[0]['actor']['sub'])->toBe($this->t['member2']);

        $log = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/automations/runs"))->assertOk();
        expect($log->json('data.items.0.status'))->toBe('success')
            ->and($log->json('data.items.0.task.title'))->toBe('Hero copy')
            ->and($log->json('data.items.0.rule.name'))->toBe('Done → mark complete');
    });

    it('runs each action in order through the Actions: assign, label, priority, due, comment, subtask, notify', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $label = (string) $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'triage', 'color' => 'task'], Api::key())->json('data.id');
        auRule($this, [
            'name' => 'New bug → triage',
            'trigger' => ['type' => 'task.created'],
            'conditions' => [['field' => 'title', 'op' => 'contains', 'value' => 'bug']],
            'actions' => [
                ['type' => 'assign', 'sub' => $this->t['member']],
                ['type' => 'add_label', 'label_id' => $label],
                ['type' => 'set_field', 'field' => 'priority', 'value' => 'high'],
                ['type' => 'set_due_relative', 'days' => 2],
                ['type' => 'add_comment', 'text' => "Closed automatically\n<b>not html</b>"],
            ],
        ])->assertCreated();
        auRule($this, [
            'name' => 'Subtask and nudge',
            'trigger' => ['type' => 'task.created'],
            'conditions' => [['field' => 'title', 'op' => 'contains', 'value' => 'bug']],
            'actions' => [['type' => 'create_subtask', 'title' => 'Reproduce'], ['type' => 'notify', 'to' => $this->t['guest']]],
        ])->assertCreated();
        $task = auTask($this, 'A bug in checkout', 'member2');
        auTask($this, 'Not this one', 'member2');
        auDrain($this);

        $row = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $task['id'])->first());
        expect($row->assignee_sub)->toBe($this->t['member'])
            ->and($row->priority)->toBe('high')
            ->and(substr((string) $row->due_on, 0, 10))->toBe(now('UTC')->addDays(2)->format('Y-m-d'));
        $labels = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('task_labels')->where('task_id', $task['id'])->pluck('label_id')->map(fn ($l): string => trim((string) $l))->all());
        expect($labels)->toBe([$label]);
        $comment = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('comments')->where('task_id', $task['id'])->first());
        expect($comment->body_text)->toContain('Closed automatically')
            ->and((string) $comment->body)->not->toContain('<b>"')
            ->and($comment->author_sub)->toBe($this->t['member2']);
        $sub = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('parent_id', $task['id'])->value('title'));
        expect($sub)->toBe('Reproduce');
        auDrain($this);
        expect(auInbox($this, $this->t['guest'], 'automation_notice'))->toHaveCount(1)
            ->and(auInbox($this, $this->t['member'], 'assigned'))->toHaveCount(1); // an automation's assignment notifies as a person's does
        // The second task did not match the condition: skipped, logged.
        $skipped = array_values(array_filter(auRuns($this), fn (object $r): bool => $r->status === 'skipped'));
        expect($skipped)->toHaveCount(2)->and($skipped[0]->error_code)->toBe('conditions');
    });

    it('stamps what a run writes with automation:{rule} and its chain (ADR-0022 cause metadata)', function () {
        $ruleId = (string) auRule($this)->json('data.id');
        $task = auTask($this);
        auMove($this, $task['id'], 1);
        auDrain($this);
        $payloads = DB::table('outbox')->where('event', TaskChanged::class)->orderBy('id')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true))
            ->filter(fn (array $p): bool => $p['task_id'] === $task['id'])->values()->all();
        $caused = array_values(array_filter($payloads, fn (array $p): bool => isset($p['cause'])));
        expect($caused)->toHaveCount(1)
            ->and($caused[0]['cause'])->toBe("automation:{$ruleId}")
            ->and($caused[0]['cause_chain'])->toBe([$ruleId]);
    });

    it('never loops: two rules undoing each other stop at their own change', function () {
        $a = (string) auRule($this, ['name' => 'Ping', 'trigger' => ['type' => 'task.moved_to_section', 'section_id' => $this->sections[1]], 'actions' => [['type' => 'move_to_section', 'section_id' => $this->sections[0]]]])->json('data.id');
        $b = (string) auRule($this, ['name' => 'Pong', 'trigger' => ['type' => 'task.moved_to_section', 'section_id' => $this->sections[0]], 'actions' => [['type' => 'move_to_section', 'section_id' => $this->sections[1]]]])->json('data.id');
        $task = auTask($this);
        auMove($this, $task['id'], 1);
        auDrain($this);

        $runsA = auRuns($this, $a);
        $runsB = auRuns($this, $b);
        expect(array_column($runsA, 'status'))->toBe(['success', 'skipped'])
            ->and($runsA[1]->error_code)->toBe('own_change')
            ->and(array_column($runsB, 'status'))->toBe(['success'])
            ->and($runsB[0]->depth)->toBe(2)
            ->and(auSectionOf($this, $task['id']))->toBe($this->sections[1]);
    });

    it('stops a chain at depth 3 (owner decision): the fourth rule is logged as stopped', function () {
        $this->actingAs(Api::user($this->t['member2']));
        $s3 = (string) $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/sections"), ['name' => 'Review'], Api::key())->json('data.id');
        $s4 = (string) $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/sections"), ['name' => 'Shipped'], Api::key())->json('data.id');
        [$s0, $s1] = [$this->sections[0], $this->sections[1]];
        $chain = [[$s1, $s0], [$s0, $s3], [$s3, $s4], [$s4, $s1]];
        $ids = [];
        foreach ($chain as $i => [$when, $to]) {
            $ids[] = (string) auRule($this, ['name' => "R{$i}", 'trigger' => ['type' => 'task.moved_to_section', 'section_id' => $when], 'actions' => [['type' => 'move_to_section', 'section_id' => $to]]])->json('data.id');
        }
        $task = auTask($this);
        auMove($this, $task['id'], 1);
        auDrain($this);

        expect(auRuns($this, $ids[0])[0]->depth)->toBe(1)
            ->and(auRuns($this, $ids[1])[0]->depth)->toBe(2)
            ->and(auRuns($this, $ids[2])[0]->depth)->toBe(3)
            ->and(auRuns($this, $ids[3])[0]->status)->toBe('stopped')
            ->and(auRuns($this, $ids[3])[0]->error_code)->toBe('depth')
            ->and(auSectionOf($this, $task['id']))->toBe($s4);
        $log = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/automations/runs?filter=stopped"))->assertOk();
        expect($log->json('data.items'))->toHaveCount(1)->and($log->json('data.items.0.depth'))->toBe(3);
    });

    it('pauses a rule that runs more than 100 times a minute and tells its creator in the Inbox', function () {
        $ruleId = (string) auRule($this)->json('data.id');
        Api::inScope($this->ws, $this->t['owner'], function () use ($ruleId) {
            $rows = [];
            for ($i = 0; $i < 100; $i++) {
                $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'rule_id' => $ruleId, 'event_id' => (string) Str::ulid(), 'status' => 'success', 'depth' => 1, 'created_at' => now()->subSeconds(30), 'finished_at' => now()];
            }
            DB::table('automation_runs')->insert($rows);
        });
        $task = auTask($this);
        auMove($this, $task['id'], 1);
        auDrain($this);

        $rule = auRow($this, $ruleId);
        expect($rule->paused_reason)->toBe('rate')
            ->and(array_values(array_filter(auRuns($this, $ruleId), fn (object $r): bool => $r->status === 'skipped'))[0]->error_code)->toBe('rate');
        $this->actingAs(Api::user($this->t['member']));
        expect($this->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->json('data.completed'))->toBeFalse();
        expect(auInbox($this, $this->t['member2'], 'automation_paused'))->toHaveCount(1);
        $this->actingAs(Api::user($this->t['member2']));
        $inbox = $this->getJson('/api/v1/me/inbox?workspace=all')->json('items');
        $line = collect($inbox)->firstWhere('kind', 'automation_paused');
        expect($line['rule'])->toBe('Done → mark complete')
            ->and($line['link'])->toBe("/w/{$this->ws['slug']}/p/{$this->project['id']}/automations");

        // Resume: it runs again.
        $this->postJson(Api::url($this->ws, "automations/{$ruleId}/resume"))->assertOk()->assertJsonPath('data.status', 'active');
    });

    it('counts a bulk move as one event for the rate: a bulk of many tasks into Done does not pause the rule', function () {
        $ruleId = (string) auRule($this)->json('data.id');
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $ids[] = auTask($this, "Bulk {$i}")['id'];
        }
        // 100 earlier runs of ONE bulk this minute: still one event for the rate.
        $batch = (string) Str::ulid();
        Api::inScope($this->ws, $this->t['owner'], function () use ($ruleId, $batch) {
            $rows = [];
            for ($i = 0; $i < 100; $i++) {
                $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'rule_id' => $ruleId, 'event_id' => (string) Str::ulid(), 'status' => 'success', 'depth' => 1, 'batch_id' => $batch, 'created_at' => now()->subSeconds(20), 'finished_at' => now()];
            }
            DB::table('automation_runs')->insert($rows);
        });
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, 'tasks/bulk'), ['action' => 'move', 'task_ids' => $ids, 'value' => ['project_id' => $this->project['id'], 'section_id' => $this->sections[1]]], Api::key())->assertOk();
        auDrain($this);

        $mine = array_values(array_filter(auRuns($this, $ruleId), fn (object $r): bool => in_array($r->task_id, $ids, true)));
        expect($mine)->toHaveCount(3)
            ->and(array_unique(array_column($mine, 'batch_id')))->toHaveCount(1)
            ->and($mine[0]->batch_id)->not->toBeNull()
            ->and(array_column($mine, 'status'))->toBe(['success', 'success', 'success'])
            ->and(auRow($this, $ruleId)->paused_reason)->toBeNull();
    });

    it('pauses the rule of a creator who can no longer edit the project, and Resume checks again', function () {
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->update(['role' => 'admin']));
        $ruleId = (string) auRule($this, [], 'member')->json('data.id');
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->update(['role' => 'viewer']));
        $task = auTask($this, 'Hero copy', 'member2');
        auMove($this, $task['id'], 1, 'member2');
        auDrain($this);

        expect(auRow($this, $ruleId)->paused_reason)->toBe('access')
            ->and(auRuns($this, $ruleId)[0]->error_code)->toBe('creator_access');
        $this->actingAs(Api::user($this->t['member2']));
        expect($this->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->json('data.completed'))->toBeFalse();
        auDrain($this);
        expect(auInbox($this, $this->t['member'], 'automation_paused'))->toHaveCount(1);
        // Resume makes the one who resumes it the one it runs as (never the creator who lost access).
        $this->postJson(Api::url($this->ws, "automations/{$ruleId}/resume"))->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.created_by.sub', $this->t['member2']);
    });

    it('runs a switched-on or restored rule as the admin who switched it on, never as its old creator (security S1)', function () {
        $ruleId = (string) auRule($this, [], 'member2')->json('data.id');
        $this->putJson(Api::url($this->ws, "automations/{$ruleId}/enabled"), ['enabled' => false], Api::ifMatch(1))->assertOk();
        $this->actingAs(Api::user($this->t['owner']));
        $this->putJson(Api::url($this->ws, "automations/{$ruleId}/enabled"), ['enabled' => true], Api::ifMatch(2))->assertOk()->assertJsonPath('data.created_by.sub', $this->t['owner']);
        $this->actingAs(Api::user($this->t['member2']));
        $undo = (string) $this->deleteJson(Api::url($this->ws, "automations/{$ruleId}"))->json('data.undo_token');
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect(auRow($this, $ruleId)->created_by)->toBe($this->t['member2']);
    });

    it('starts no rule when a task is only reordered within its section, nor on a system\'s own change', function () {
        $ruleId = (string) auRule($this)->json('data.id');
        $task = auTask($this);
        $other = auTask($this, 'Second');
        auMove($this, $task['id'], 1);
        auMove($this, $other['id'], 1);
        auDrain($this);
        $before = count(auRuns($this, $ruleId));
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/move"), ['project_id' => $this->project['id'], 'section_id' => $this->sections[1], 'after_id' => $other['id']])->assertOk();
        DB::transaction(fn () => app(Outbox::class)->record(new TaskChanged('updated', $this->ws['id'], $task['id'], 'system:erasure', '', [], [], ['assignees'], ['assignees' => []])));
        auDrain($this);
        expect(auRuns($this, $ruleId))->toHaveCount($before);
    });

    it('caps a project at 50 live rules (422)', function () {
        Api::inScope($this->ws, $this->t['owner'], function () {
            $rows = [];
            for ($i = 0; $i < 50; $i++) {
                $rows[] = ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'project_id' => $this->project['id'], 'name' => "R{$i}", 'created_by' => $this->t['member2'], 'trigger' => '{"type":"task.created"}', 'conditions' => '[]', 'actions' => '[{"type":"complete"}]', 'created_at' => now(), 'updated_at' => now()];
            }
            DB::table('automation_rules')->insert($rows);
        });
        auRule($this)->assertUnprocessable()->assertJsonValidationErrors(['rule']);
    });

    it('re-checks the task at run time: one that left the project before its run is skipped', function () {
        $ruleId = (string) auRule($this, ['trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'complete']]])->json('data.id');
        $task = auTask($this);
        app(DrainOutbox::class)->handle(500); // queued (a sync job may have run it: put it back)
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('automation_runs')->where('rule_id', $ruleId)->update(['status' => 'queued', 'finished_at' => null, 'error_code' => null, 'actions' => null]));
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_tasks')->where('task_id', $task['id'])->delete());
        auDrain($this);
        $run = auRuns($this, $ruleId)[0];
        expect($run->status)->toBe('skipped')->and($run->error_code)->toBe('task_hidden');
    });

    it('pauses the rules of a creator who left the workspace and tells the project admins', function () {
        $ruleId = (string) auRule($this, [], 'member2')->json('data.id');
        app(PauseAutomationsOfCreator::class)->left(new MemberLeft($this->ws['id'], $this->t['member2'], 4));
        expect(auRow($this, $ruleId)->paused_reason)->toBe('access');
        auDrain($this);
        expect(auInbox($this, $this->t['owner'], 'automation_paused'))->toHaveCount(1);
    });

    it('never runs on an import\'s event (rule 8)', function () {
        $ruleId = (string) auRule($this, ['trigger' => ['type' => 'task.created']])->json('data.id');
        $task = auTask($this);
        DB::table('automation_runs')->delete();
        DB::table('processed_events')->delete();
        DB::transaction(fn () => app(Outbox::class)->record(new TaskChanged('created', $this->ws['id'], $task['id'], $this->t['member'], cause: CausedEvent::IMPORT)));
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('automation_runs')->delete());
        auDrain($this);
        $runs = auRuns($this, $ruleId);
        // Only the person's own create (recorded before) may have a run; the import's never.
        $importEvent = DB::table('outbox')->where('payload', 'like', '%"cause":"import"%')->value('id');
        expect(array_filter($runs, fn (object $r): bool => $r->event_id === $importEvent))->toBeEmpty();
    });

    it('runs once per (rule, event) even when the event is handed over twice', function () {
        $ruleId = (string) auRule($this, ['trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'add_comment', 'text' => 'Hi']]])->json('data.id');
        $task = auTask($this);
        $event = new TaskChanged('created', $this->ws['id'], $task['id'], $this->t['member'], (string) Str::ulid());
        $queue = app(QueueAutomations::class);
        DB::transaction(fn () => $queue->task($event, $event->eventId));
        DB::transaction(fn () => $queue->task($event, $event->eventId));
        expect(array_filter(auRuns($this, $ruleId), fn (object $r): bool => $r->event_id === $event->eventId))->toHaveCount(1);
    });

    it('logs a 409 as conflict after one retry on a fresh read', function () {
        // A writer that always meets a newer version (someone else keeps writing the task).
        $writes = new class implements AutomationFieldWrites
        {
            public int $tries = 0;

            public function addLabel(WorkspaceContext $context, string $taskId, string $labelId, int $ifMatch): bool
            {
                $this->tries++;
                throw new VersionConflict([], $ifMatch + 1);
            }

            public function setField(WorkspaceContext $context, string $taskId, string $fieldId, mixed $value, int $ifMatch): void {}

            public function labelsOf(string $taskId): array
            {
                return [];
            }

            public function existingLabels(array $labelIds): array
            {
                return $labelIds;
            }

            public function fieldsOfProject(string $projectId, array $fieldIds): array
            {
                return $fieldIds;
            }
        };
        app()->instance(AutomationFieldWrites::class, $writes);
        $ruleId = (string) auRule($this, ['trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'add_label', 'label_id' => (string) Str::ulid()]]])->json('data.id');
        auTask($this);
        auDrain($this);
        $run = auRuns($this, $ruleId)[0];
        expect($run->status)->toBe('conflict')->and($run->error_code)->toBe('version_conflict')->and($writes->tries)->toBe(2);
    });

    it('fires "Field changed: priority" and "Comment added"', function () {
        $p = (string) auRule($this, ['name' => 'P', 'trigger' => ['type' => 'field.changed', 'field' => 'priority'], 'conditions' => [['field' => 'priority', 'op' => 'is', 'value' => 'urgent']], 'actions' => [['type' => 'add_comment', 'text' => 'Urgent!']]])->json('data.id');
        $c = (string) auRule($this, ['name' => 'C', 'trigger' => ['type' => 'comment.added'], 'actions' => [['type' => 'set_field', 'field' => 'priority', 'value' => 'low']]])->json('data.id');
        $task = auTask($this);
        $this->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['priority' => 'urgent'], Api::ifMatch(1))->assertOk();
        auDrain($this);
        // P comments (depth 1) → C sets priority low (depth 2) → P's condition no longer holds: skipped.
        expect(array_column(auRuns($this, $p), 'status'))->toBe(['success', 'skipped'])
            ->and(array_column(auRuns($this, $c), 'status'))->toBe(['success'])
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('tasks')->where('id', $task['id'])->value('priority')))->toBe('low');
    });
});
