<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Events\AccountErased;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use App\Modules\Tasks\Application\Actions\PauseAutomationsOfCreator;
use App\Modules\Tasks\Application\Actions\RunAutomation;
use App\Modules\Tasks\Domain\Events\AutomationPaused;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Api;

/*
 * M7.8 (ADR-0022): what runs on the owner connection across workspaces — automations:due (the
 * due-date trigger in the creator's time zone, and lost runs), automations:prune (30 days) and the
 * erasure (spec 18). Like WebhookRetentionTest these rows are committed, so the test cleans up.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->owner = DB::connection('pgsql_owner');
    $this->actingAs(Api::user($this->t['member2']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = array_column($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'), 'id');
});

afterEach(function () {
    $this->owner->table('automation_rules')->where('workspace_id', $this->ws['id'])->delete();
    $this->owner->table('notifications')->where('workspace_id', $this->ws['id'])->delete();
});

function arRule(object $test, array $body): string
{
    $test->actingAs(Api::user($test->t['member2']));

    return (string) $test->postJson(Api::url($test->ws, "projects/{$test->project['id']}/automations"), [
        'name' => 'Rule', 'conditions' => [], ...$body,
    ], Api::key())->assertCreated()->json('data.id');
}

/** @return list<object> */
function arRuns(object $test, string $ruleId): array
{
    return $test->owner->table('automation_runs')->where('rule_id', $ruleId)->orderBy('id')->get()->all();
}

it('fires "due date approaching" once per task and due day, in the creator\'s time zone (automations:due)', function (string $zone) {
    DB::table('user_profiles')->where('sub', $this->t['member2'])->update(['timezone' => $zone]);
    $ruleId = arRule($this, ['trigger' => ['type' => 'due.approaching', 'days' => 1], 'actions' => [['type' => 'set_field', 'field' => 'priority', 'value' => 'urgent']]]);
    $make = fn (string $title, string $due): string => (string) $this->postJson(Api::url($this->ws, 'tasks'), ['title' => $title, 'project_id' => $this->project['id'], 'section_id' => $this->sections[0], 'due_on' => $due], Api::key())->json('data.id');
    $soon = $make('Tomorrow', now($zone)->addDay()->format('Y-m-d'));
    $make('Next week', now($zone)->addDays(3)->format('Y-m-d'));
    $this->owner->table('automation_runs')->where('rule_id', $ruleId)->delete(); // (task.created events are not this rule's)

    Artisan::call('automations:due');
    Artisan::call('automations:due');
    foreach ($this->owner->table('automation_runs')->where('rule_id', $ruleId)->where('status', 'queued')->pluck('id') as $id) {
        app(RunAutomation::class)->handle($this->ws['id'], (string) $id);
    }
    app(DrainOutbox::class)->handle(500);

    $runs = arRuns($this, $ruleId);
    expect($runs)->toHaveCount(1)
        ->and($runs[0]->status)->toBe('success')
        ->and($runs[0]->event_id)->toBe('due:'.$soon.':'.now($zone)->addDay()->format('Y-m-d'))
        ->and($this->owner->table('tasks')->where('id', $soon)->value('priority'))->toBe('urgent');
})->with(['Europe/Budapest', 'UTC', 'America/Mexico_City']);

it('prunes runs older than 30 days', function () {
    $ruleId = arRule($this, ['trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'complete']]]);
    $this->owner->table('automation_runs')->insert([
        ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'rule_id' => $ruleId, 'event_id' => 'old', 'status' => 'success', 'depth' => 1, 'created_at' => now()->subDays(31)],
        ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'rule_id' => $ruleId, 'event_id' => 'new', 'status' => 'success', 'depth' => 1, 'created_at' => now()->subDays(29)],
    ]);
    Artisan::call('automations:prune');
    expect(array_column(arRuns($this, $ruleId), 'event_id'))->toBe(['new']);
});

it('pauses an erased creator\'s rules and forgets them (spec 18), never deleting a rule', function () {
    $live = arRule($this, ['trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'complete']]]);
    $deleted = arRule($this, ['trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'complete']]]);
    $this->deleteJson(Api::url($this->ws, "automations/{$deleted}"))->assertOk();
    app(PauseAutomationsOfCreator::class)->erased(new AccountErased($this->t['member2']));

    foreach ([$live, $deleted] as $id) {
        $row = $this->owner->table('automation_rules')->where('id', $id)->first();
        expect($row)->not->toBeNull()
            ->and($row->paused_reason)->toBe('erased')
            ->and($row->created_by)->toBeNull()
            ->and($row->deleted_by)->toBeNull();
    }
    // A rule of someone else that names them forgets them and pauses (security review S4).
    $this->actingAs(Api::user($this->t['owner']));
    $named = (string) $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/automations"), [
        'name' => 'Names', 'trigger' => ['type' => 'task.created'],
        'conditions' => [['field' => 'assignee', 'op' => 'is', 'value' => $this->t['admin']]],
        'actions' => [['type' => 'assign', 'sub' => $this->t['admin']], ['type' => 'notify', 'to' => $this->t['admin']]],
    ], Api::key())->assertCreated()->json('data.id');
    app(PauseAutomationsOfCreator::class)->erased(new AccountErased($this->t['admin']));
    $row = $this->owner->table('automation_rules')->where('id', $named)->first();
    expect((string) $row->conditions.(string) $row->actions)->not->toContain($this->t['admin'])
        ->and($row->paused_reason)->toBe('erased')
        ->and($row->created_by)->toBe($this->t['owner']);
    $this->postJson(Api::url($this->ws, "automations/{$named}/resume"))->assertUnprocessable();

    // The workspace's owner and admin administer the project: they are told (once per live rule). Read
    // from the outbox itself — a parallel test's drain may hold these committed rows (skip locked).
    $told = $this->owner->table('outbox')->where('event', AutomationPaused::class)->get(['payload'])
        ->map(fn (object $r): array => json_decode((string) $r->payload, true))
        ->filter(fn (array $p): bool => $p['workspace_id'] === $this->ws['id'] && in_array($this->t['owner'], $p['recipients'], true));
    expect($told)->toHaveCount(2);
});
