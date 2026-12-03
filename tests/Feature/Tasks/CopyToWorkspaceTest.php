<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M7.13 (ADR-0026; Figma 167:26646): a task copied into another workspace of the same person —
 * read in the source scope, written in a separate transaction in the target scope; nothing of the
 * source (its name, its people, its ids) reaches the target.
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-26 10:00:00 UTC'));
    $this->t = Api::team('Alpha Source');
    $this->ws = $this->t['ws'];
    // A stranger to the target: a person of the source only (their name must not travel).
    $this->outsider = $this->t['member2'];
    // The target: member is a member there too, owner is not; "Target Owner" owns it.
    $this->targetOwner = Tenancy::sub();
    Tenancy::profile($this->targetOwner);
    $this->target = Tenancy::workspace('Bravo Target', [$this->targetOwner => 'owner', $this->t['member'] => 'member']);

    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch Secret', 'template' => 'kanban'], Api::key())->json('data');
    $this->sections = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections'))->pluck('id', 'name')->all();
    $this->destination = $this->postJson(Api::url($this->target, 'projects'), ['name' => 'Q1 launches', 'template' => 'kanban'], Api::key())->json('data');
    $this->destinationSections = collect($this->getJson(Api::url($this->target, "projects/{$this->destination['id']}/tasks"))->json('sections'))->pluck('id', 'name')->all();
});

/** A source task; a description is written after it (the create does not take one). */
function cwTask(object $test, array $body): array
{
    $description = $body['description'] ?? null;
    unset($body['description']);
    $task = $test->postJson(Api::url($test->ws, 'tasks'), ['project_id' => $test->project['id'], 'section_id' => $test->sections['To do'], ...$body], Api::key())->assertCreated()->json('data');
    if ($description === null) {
        return $task;
    }

    return $test->patchJson(Api::url($test->ws, "tasks/{$task['id']}"), ['description' => $description], Api::ifMatchDescription((int) $task['version']))->assertOk()->json('data');
}

/** @param array<string, mixed> $body */
function cwCopy(object $test, string $taskId, array $body = [], ?array $headers = null): TestResponse
{
    return $test->postJson(Api::url($test->ws, "tasks/{$taskId}/copy-to-workspace"), [
        'workspace_id' => $test->target['id'],
        'project_id' => $test->destination['id'],
        'section_id' => $test->destinationSections['In progress'],
        'options' => ['subtasks' => true, 'description' => true, 'labels' => true, 'custom_fields' => true, 'due_dates' => true],
        ...$body,
    ], $headers ?? Api::key());
}

function cwWords(array $nodes): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $nodes]]];
}

/** Every row the target workspace holds in these tables, as text (raw SQL, the target's scope). */
function cwTargetRows(object $test): string
{
    return Api::inScope($test->target, $test->targetOwner, function () use ($test): string {
        $rows = [];
        foreach (['tasks', 'task_assignees', 'project_tasks', 'activities', 'audit_logs', 'labels', 'task_labels', 'task_field_values', 'task_followers', 'notifications', 'undo_tokens'] as $table) {
            foreach (DB::select("select t::text as row from {$table} t where t.workspace_id = ?", [$test->target['id']]) as $row) {
                $rows[] = $table.': '.$row->row;
            }
        }
        // The outbox is a platform table: the target's events name its id.
        foreach (DB::select('select t::text as row from outbox t where t::text like ?', ['%'.$test->target['id'].'%']) as $row) {
            $rows[] = 'outbox: '.$row->row;
        }

        return implode("\n", $rows);
    });
}

describe('copy a task to another workspace — M7.13', function () {
    it('copies title, description, subtasks, due dates, labels and fields into a project and section there; Undo trashes the copy', function () {
        $label = $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'Design', 'color' => 'task'], Api::key())->json('data.id');
        $this->postJson(Api::url($this->ws, 'labels'), ['name' => 'Urgent', 'color' => 'pay'], Api::key());
        $urgent = collect($this->getJson(Api::url($this->ws, 'labels'))->json('data'))->firstWhere('name', 'Urgent')['id'];
        $original = cwTask($this, ['title' => 'Translate landing', 'priority' => 'high', 'start_on' => '2026-12-01', 'due_on' => '2026-12-05',
            'description' => cwWords([['type' => 'text', 'text' => 'Three locales.']])]);
        cwTask($this, ['title' => 'DE', 'project_id' => null, 'section_id' => null, 'parent_id' => $original['id']]);
        cwTask($this, ['title' => 'RU', 'project_id' => null, 'section_id' => null, 'parent_id' => $original['id']]);
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/labels"), ['label_ids' => [$label, $urgent]])->assertOk();
        // The target already has "design" (matched case-insensitively), not "Urgent" (created: a member may).
        $existing = $this->postJson(Api::url($this->target, 'labels'), ['name' => 'design', 'color' => 'mail'], Api::key())->json('data.id');

        $copy = cwCopy($this, $original['id'])->assertCreated();

        $data = $copy->json('data');
        expect($data['workspace'])->toBe(['id' => $this->target['id'], 'slug' => $this->target['slug'], 'name' => 'Bravo Target'])
            ->and($data['project'])->toBe(['id' => $this->destination['id'], 'name' => 'Q1 launches'])
            ->and($data['section'])->toBe(['id' => $this->destinationSections['In progress'], 'name' => 'In progress'])
            ->and($data['tasks'])->toBe(3)
            ->and($copy->json('skipped'))->toBe(['labels' => [], 'fields' => [], 'assignees' => 0])
            ->and($copy->json('undo_token'))->toBeString();

        $this->getJson(Api::url($this->ws, "tasks/{$data['id']}"))->assertNotFound();
        $there = $this->getJson(Api::url($this->target, "tasks/{$data['id']}"))->assertOk()->json('data');
        expect($there)->toMatchArray(['title' => 'Translate landing', 'priority' => 'high', 'start_on' => '2026-12-01', 'due_on' => '2026-12-05', 'created_by' => $this->t['member'], 'completed' => false])
            ->and($there['description'])->toEqual(cwWords([['type' => 'text', 'text' => 'Three locales.']]))
            ->and($there['subtasks']['total'])->toBe(2);
        $labels = Api::inScope($this->target, $this->targetOwner, fn () => DB::table('task_labels')->join('labels', 'labels.id', '=', 'task_labels.label_id')->where('task_labels.task_id', $data['id'])->orderBy('labels.name')->pluck('labels.id', 'labels.name')->all());
        expect(array_keys($labels))->toBe(['design', 'Urgent'])->and(trim((string) $labels['design']))->toBe($existing);
        expect(collect($this->getJson(Api::url($this->target, "projects/{$this->destination['id']}/tasks"))->json('data'))->where('id', $data['id'])->first()['section_id'] ?? null)
            ->toBe($this->destinationSections['In progress']);
        // The source task is unchanged and has no trace of the copy in its activity.
        expect(collect($this->getJson(Api::url($this->ws, "tasks/{$original['id']}/timeline"))->json('items'))->pluck('kind')->filter(fn ($k) => str_contains((string) $k, 'cop'))->all())->toBe([]);

        $this->postJson('/api/v1/undo/'.$copy->json('undo_token'))->assertOk();
        $this->getJson(Api::url($this->target, "tasks/{$data['id']}"))->assertNotFound();
        $this->getJson(Api::url($this->ws, "tasks/{$original['id']}"))->assertOk();
    });

    it('copies only the title (and type, priority) when no option is chosen', function () {
        $original = cwTask($this, ['title' => 'Plain', 'type' => 'approval', 'due_on' => '2026-12-05', 'description' => cwWords([['type' => 'text', 'text' => 'x']])]);
        cwTask($this, ['title' => 'Sub', 'project_id' => null, 'section_id' => null, 'parent_id' => $original['id']]);

        $data = cwCopy($this, $original['id'], ['options' => []])->assertCreated()->json('data');

        $there = $this->getJson(Api::url($this->target, "tasks/{$data['id']}"))->assertOk()->json('data');
        expect([$there['title'], $there['type'], $there['approval_status'], $there['due_on'], $there['description'], $there['subtasks']['total']])
            ->toBe(['Plain', 'approval', 'pending', null, null, 0])
            ->and($data['tasks'])->toBe(1);
    });

    it('turns mentions and task links into plain text; no source name, person or id reaches the target', function () {
        $linked = cwTask($this, ['title' => 'Linked secret task']);
        $original = cwTask($this, ['title' => 'Kickoff', 'assignee_sub' => $this->outsider]);
        $comment = $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/comments"), ['body' => cwWords([['type' => 'text', 'text' => 'Source comment']])], Api::key())->assertCreated();

        $this->patchJson(Api::url($this->ws, "tasks/{$original['id']}"), ['description' => cwWords([
            ['type' => 'text', 'text' => 'Ask '],
            ['type' => 'mention', 'attrs' => ['id' => $this->outsider, 'label' => 'Outsider Olga']],
            ['type' => 'text', 'text' => ' and '],
            ['type' => 'mention', 'attrs' => ['id' => $this->t['member'], 'label' => 'Member Mia']],
            ['type' => 'text', 'text' => ' about '],
            ['type' => 'taskRef', 'attrs' => ['id' => $linked['id'], 'workspace' => $this->ws['id']]],
        ])], Api::ifMatchDescription((int) $original['version']))->assertOk();
        expect(json_encode($this->getJson(Api::url($this->ws, "tasks/{$original['id']}"))->json('data.description')))->toContain('Outsider Olga')->toContain($linked['id']);

        $copy = cwCopy($this, $original['id'])->assertCreated();

        $there = $this->getJson(Api::url($this->target, "tasks/{$copy->json('data.id')}"))->assertOk()->json('data');
        // The member of both keeps their name as words; the outsider is a bare "@"; the link is "#".
        expect($there['description'])->toEqual(cwWords([['type' => 'text', 'text' => 'Ask @ and @Member Mia about #']]))
            ->and($there['assignees'] ?? [])->toBe([])
            ->and($copy->json('skipped.assignees'))->toBe(1);
        $rows = cwTargetRows($this);
        foreach ([$this->ws['id'], $this->ws['slug'], 'Alpha Source', 'Launch Secret', 'Linked secret task', 'Outsider Olga', $this->outsider, 'Test '.$this->outsider,
            $original['id'], $linked['id'], $this->project['id'], $comment->json('data.id'), 'Source comment'] as $secret) {
            expect(str_contains($rows, (string) $secret))->toBeFalse("the target holds {$secret}");
        }
        // The target's timeline says where from without naming it; the audit trail on both sides.
        $timeline = collect($this->getJson(Api::url($this->target, "tasks/{$copy->json('data.id')}/timeline"))->json('items'));
        expect($timeline->pluck('kind')->all())->toContain('copied_in');
        $in = Api::inScope($this->target, $this->targetOwner, fn () => DB::table('audit_logs')->where('action', 'task.copied_in')->first());
        expect([$in->subject_id, $in->actor_sub, $in->workspace_id])->toBe([$copy->json('data.id'), $this->t['member'], $this->target['id']]);
        $out = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'task.copied_out')->first());
        expect([$out->subject_id, $out->actor_sub, $out->workspace_id])->toBe([$original['id'], $this->t['member'], $this->ws['id']])
            ->and((string) $out->before.(string) $out->after)->not->toContain($this->target['id'])
            ->and((string) $out->before.(string) $out->after)->not->toContain('Bravo')
            ->and((string) $out->before.(string) $out->after)->not->toContain($copy->json('data.id'));
    });

    it('keeps an assignee who is a member there, and leaves out one who is not', function () {
        Tenancy::join($this->target, $this->t['admin'], 'member');
        $original = cwTask($this, ['title' => 'Shared']);
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/assignees"), ['assignees' => [$this->outsider, $this->t['admin']]], Api::ifMatch(1))->assertOk();

        $copy = cwCopy($this, $original['id'])->assertCreated();

        expect($this->getJson(Api::url($this->target, "tasks/{$copy->json('data.id')}"))->json('data.assignees'))->toBe([$this->t['admin']])
            ->and($copy->json('skipped.assignees'))->toBe(1);
    });

    it('matches custom fields by name and type; the rest are skipped and named', function () {
        $field = fn (array $ws, string $project, string $name, string $type, array $options = []) => $this->postJson(Api::url($ws, "projects/{$project}/fields"), ['name' => $name, 'type' => $type, 'options' => $options], Api::key())->assertCreated()->json('data.id');
        $notes = $field($this->ws, $this->project['id'], 'Notes', 'text');
        $budget = $field($this->ws, $this->project['id'], 'Budget (€)', 'number');
        $client = $field($this->ws, $this->project['id'], 'Client', 'text');
        $stage = $field($this->ws, $this->project['id'], 'Stage', 'select', [['name' => 'Draft'], ['name' => 'Final']]);
        $field($this->target, $this->destination['id'], 'notes', 'text');
        $field($this->target, $this->destination['id'], 'Budget (€)', 'text'); // another type: skipped
        $field($this->target, $this->destination['id'], 'Stage', 'select', [['name' => 'Final']]);
        $original = cwTask($this, ['title' => 'Fields']);
        $options = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/extras"))->json('data.fields'))->firstWhere('id', $stage)['options'];
        foreach ([[$notes, 'Hello'], [$budget, 12.5], [$client, 'Acme'], [$stage, collect($options)->firstWhere('name', 'Final')['id']]] as [$id, $value]) {
            $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/fields/{$id}"), ['value' => $value])->assertOk();
        }

        $copy = cwCopy($this, $original['id'])->assertCreated();

        expect($copy->json('skipped.fields'))->toBe(['Budget (€)', 'Client']);
        $extras = $this->getJson(Api::url($this->target, "tasks/{$copy->json('data.id')}/extras"))->assertOk()->json('data');
        $defs = collect($this->getJson(Api::url($this->target, "projects/{$this->destination['id']}/extras"))->json('data.fields'))->keyBy('name');
        expect($extras['values'][$defs['notes']['id']])->toBe('Hello')
            ->and($extras['values'][$defs['Stage']['id']])->toBe($defs['Stage']['options'][0]['id'])
            ->and(count($extras['values']))->toBe(2);
    });

    it('never carries the values or names of fields of a private project the person cannot see, nor of one the task left (rule 2)', function () {
        $original = cwTask($this, ['title' => 'Multi-homed']);
        $open = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'Open note', 'type' => 'text'], Api::key())->assertCreated()->json('data.id');
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/fields/{$open}"), ['value' => 'visible value'])->assertOk();
        $this->postJson(Api::url($this->target, "projects/{$this->destination['id']}/fields"), ['name' => 'Open note', 'type' => 'text'], Api::key())->assertCreated();

        $this->postJson(Api::url($this->target, "projects/{$this->destination['id']}/fields"), ['name' => 'Salary band', 'type' => 'text'], Api::key())->assertCreated();

        // The owner's private project, which the person is not in; the task sits in it as well.
        $this->actingAs(Api::user($this->t['owner']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Hidden budget', 'visibility' => 'private'], Api::key())->json('data.id');
        $secretSection = $this->postJson(Api::url($this->ws, "projects/{$secret}/sections"), ['name' => 'Col'], Api::key())->assertCreated()->json('data.id');
        $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/projects"), ['project_id' => $secret, 'section_id' => $secretSection], Api::key())->assertSuccessful();
        $hidden = $this->postJson(Api::url($this->ws, "projects/{$secret}/fields"), ['name' => 'Salary band', 'type' => 'text'], Api::key())->assertCreated()->json('data.id');
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/fields/{$hidden}"), ['value' => 'classified-value'])->assertOk();
        $unmatched = $this->postJson(Api::url($this->ws, "projects/{$secret}/fields"), ['name' => 'Cost center', 'type' => 'text'], Api::key())->assertCreated()->json('data.id');
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/fields/{$unmatched}"), ['value' => 'cc-9'])->assertOk();

        $this->actingAs(Api::user($this->t['member']));
        $copy = cwCopy($this, $original['id'])->assertCreated();

        expect(json_encode($copy->json('skipped')))->not->toContain('Salary band')->and(json_encode($copy->json('skipped')))->not->toContain('Cost center')
            ->and($copy->json('skipped.fields'))->toBe([])
            ->and(cwTargetRows($this))->not->toContain('classified-value')->and(cwTargetRows($this))->toContain('visible value');
    });

    it('copies without a project as the person\'s own private task there; fields are then skipped', function () {
        $field = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'Notes', 'type' => 'text'], Api::key())->json('data.id');
        $original = cwTask($this, ['title' => 'Mine']);
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/fields/{$field}"), ['value' => 'x'])->assertOk();

        $copy = cwCopy($this, $original['id'], ['project_id' => null, 'section_id' => null])->assertCreated();

        expect($copy->json('data.project'))->toBeNull()->and($copy->json('skipped.fields'))->toBe(['Notes']);
        $there = $this->getJson(Api::url($this->target, "tasks/{$copy->json('data.id')}"))->assertOk()->json('data');
        expect($there['projects'])->toBe([]);
        $this->actingAs(Api::user($this->targetOwner));
        $this->getJson(Api::url($this->target, "tasks/{$copy->json('data.id')}"))->assertNotFound();
    });

    it('keeps the due instant and the all-day dates exactly, whatever the person\'s time zone', function (string $zone) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);
        $timed = cwTask($this, ['title' => 'Timed', 'due_at' => '2026-12-03T23:30:00Z']);
        $allDay = cwTask($this, ['title' => 'All day', 'start_on' => '2026-12-01', 'due_on' => '2026-12-04']);

        $a = $this->getJson(Api::url($this->target, 'tasks/'.cwCopy($this, $timed['id'])->assertCreated()->json('data.id')))->json('data');
        $b = $this->getJson(Api::url($this->target, 'tasks/'.cwCopy($this, $allDay['id'])->assertCreated()->json('data.id')))->json('data');

        expect((new DateTimeImmutable($a['due_at']))->getTimestamp())->toBe((new DateTimeImmutable('2026-12-03T23:30:00Z'))->getTimestamp())
            ->and([$a['due_on'], $a['due_at'] === $timed['due_at']])->toBe([$timed['due_on'], true])
            ->and([$b['start_on'], $b['due_on'], $b['due_at']])->toBe(['2026-12-01', '2026-12-04', null]);
    })->with(['Europe/Budapest', 'UTC', 'America/Mexico_City']);

    it('drops links into this app (they name the source workspace and a task), keeps their words and other links', function () {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $internal = "https://{$host}/w/{$this->ws['slug']}?task=01JINTERNALTASKAAAAAAAAAAA";
        $original = cwTask($this, ['title' => 'Links', 'description' => cwWords([
            ['type' => 'text', 'text' => 'see the brief', 'marks' => [['type' => 'link', 'attrs' => ['href' => $internal]]]],
            ['type' => 'text', 'text' => ' and '],
            ['type' => 'text', 'text' => 'the docs', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.org/docs']]]],
        ])]);
        expect(json_encode($original['description']))->toContain('01JINTERNALTASKAAAAAAAAAAA');

        $copy = cwCopy($this, $original['id'])->assertCreated();

        $there = $this->getJson(Api::url($this->target, "tasks/{$copy->json('data.id')}"))->json('data.description');
        $nodes = $there['content'][0]['content'];
        expect(implode('', array_column($nodes, 'text')))->toBe('see the brief and the docs')
            ->and(json_encode($there))->toContain('https:\/\/example.org\/docs');
        $rows = cwTargetRows($this);
        expect($rows)->not->toContain('01JINTERNALTASKAAAAAAAAAAA')->not->toContain($this->ws['slug']);
    });

    it('leaves the field values out where the plan has no custom fields', function () {
        $field = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/fields"), ['name' => 'Notes', 'type' => 'text'], Api::key())->json('data.id');
        $this->postJson(Api::url($this->target, "projects/{$this->destination['id']}/fields"), ['name' => 'Notes', 'type' => 'text'], Api::key())->assertCreated();
        $original = cwTask($this, ['title' => 'Planless']);
        $this->putJson(Api::url($this->ws, "tasks/{$original['id']}/fields/{$field}"), ['value' => 'x'])->assertOk();
        config(['venttask.default_entitlements' => [...config('venttask.default_entitlements'), 'custom_fields.enabled' => false]]);

        $copy = cwCopy($this, $original['id'])->assertCreated();

        expect($copy->json('skipped.fields'))->toBe(['Notes'])
            ->and(Api::inScope($this->target, $this->targetOwner, fn () => DB::table('task_field_values')->where('task_id', $copy->json('data.id'))->count()))->toBe(0);
    });
});

describe('who may copy where — M7.13', function () {
    it('answers 404 for a target the person is not a member of, or that does not exist', function () {
        $foreign = Tenancy::workspace('Charlie', [$this->targetOwner => 'owner']);
        $original = cwTask($this, ['title' => 'Nope']);

        cwCopy($this, $original['id'], ['workspace_id' => $foreign['id'], 'project_id' => null, 'section_id' => null])->assertNotFound();
        cwCopy($this, $original['id'], ['workspace_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA', 'project_id' => null, 'section_id' => null])->assertNotFound();
        // A member of the source only: the target does not exist for them.
        $this->actingAs(Api::user($this->t['owner']));
        cwCopy($this, $original['id'], ['project_id' => null, 'section_id' => null])->assertNotFound();
        expect(Api::inScope($foreign, $this->targetOwner, fn () => DB::table('tasks')->where('workspace_id', $foreign['id'])->count()))->toBe(0);
    });

    it('refuses the same workspace (that is Duplicate) with 422', function () {
        $original = cwTask($this, ['title' => 'Here']);
        cwCopy($this, $original['id'], ['workspace_id' => $this->ws['id'], 'project_id' => null, 'section_id' => null])
            ->assertUnprocessable()->assertJsonPath('code', 'copy_same_workspace');
    });

    it('answers 404 for a source task the person cannot see, and for a private task of someone else', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Hidden', 'project_id' => $secret['id']], Api::key())->json('data');
        $privateOfOwner = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Owner private'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member']));
        $mine = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'My private'], Api::key())->json('data');

        cwCopy($this, $hidden['id'])->assertNotFound();
        cwCopy($this, $privateOfOwner['id'])->assertNotFound();
        cwCopy($this, $mine['id'])->assertCreated();
        // A workspace the person is not in, as the source: 404 as for any route.
        $this->postJson('/api/v1/w/no-such-workspace/tasks/'.$mine['id'].'/copy-to-workspace', ['workspace_id' => $this->target['id']], Api::key())->assertNotFound();
    });

    it('needs editor or more in the target project; a project not visible there is 404; a section of another project 404', function () {
        $original = cwTask($this, ['title' => 'Where']);
        $this->actingAs(Api::user($this->targetOwner));
        $viewOnly = $this->postJson(Api::url($this->target, 'projects'), ['name' => 'Ops board', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->target, 'projects'), ['name' => 'Hidden', 'visibility' => 'private'], Api::key())->json('data');
        Api::addToProject($this->target, $this->targetOwner, $viewOnly['id'], $this->t['member'], 'viewer');
        $this->actingAs(Api::user($this->t['member']));

        cwCopy($this, $original['id'], ['project_id' => $viewOnly['id'], 'section_id' => null])->assertForbidden()->assertJsonPath('code', 'copy_project_read_only');
        cwCopy($this, $original['id'], ['project_id' => $hidden['id'], 'section_id' => null])->assertNotFound();
        cwCopy($this, $original['id'], ['section_id' => $this->sections['To do']])->assertNotFound(); // a source section
        expect(Api::inScope($this->target, $this->targetOwner, fn () => DB::table('tasks')->where('title', 'Where')->count()))->toBe(0);
    });

    it('lets a guest of the source not take tasks out (403)', function () {
        $original = cwTask($this, ['title' => 'Guarded']);
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'editor');
        Tenancy::join($this->target, $this->t['guest'], 'member');
        $this->actingAs(Api::user($this->t['guest']));

        cwCopy($this, $original['id'], ['project_id' => null, 'section_id' => null])->assertForbidden();
    });

    it('validates the body: a workspace id is required, options are booleans', function () {
        $original = cwTask($this, ['title' => 'Body']);
        $this->postJson(Api::url($this->ws, "tasks/{$original['id']}/copy-to-workspace"), [], Api::key())->assertUnprocessable()->assertJsonValidationErrors(['workspace_id']);
        cwCopy($this, $original['id'], ['options' => ['subtasks' => 'maybe']])->assertUnprocessable()->assertJsonValidationErrors(['options.subtasks']);
    });
});

describe('how it runs — M7.13', function () {
    it('runs the effect once per Idempotency-Key and replays the answer', function () {
        $original = cwTask($this, ['title' => 'Once']);
        $key = Api::key();

        $first = cwCopy($this, $original['id'], [], $key)->assertCreated();
        $again = cwCopy($this, $original['id'], [], $key)->assertCreated();

        expect($again->json('data.id'))->toBe($first->json('data.id'))
            ->and(Api::inScope($this->target, $this->targetOwner, fn () => DB::table('tasks')->where('title', 'Once')->count()))->toBe(1);
    });

    it('is rate limited per person', function () {
        $original = cwTask($this, ['title' => 'Many']);
        for ($i = 0; $i < 20; $i++) {
            cwCopy($this, $original['id'], ['project_id' => null, 'section_id' => null, 'options' => []])->assertCreated();
        }
        cwCopy($this, $original['id'], ['project_id' => null, 'section_id' => null, 'options' => []])->assertStatus(429);
    });

    it('never writes in a scope that holds both workspaces, and writes the source only for its audit row', function () {
        $original = cwTask($this, ['title' => 'Phases', 'description' => cwWords([['type' => 'text', 'text' => 'x']])]);
        cwTask($this, ['title' => 'Sub', 'project_id' => null, 'section_id' => null, 'parent_id' => $original['id']]);
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)\s/i', $query->sql) === 1) {
                $scope = DB::selectOne("select coalesce(current_setting('app.workspace_ids', true), '') as ids")->ids;
                $writes[] = [$scope, $query->sql];
            }
        });

        cwCopy($this, $original['id'])->assertCreated();
        DB::flushQueryLog();

        $scopes = array_values(array_unique(array_column($writes, 0)));
        foreach ($scopes as $scope) {
            // One workspace per write (or none: the platform's idempotency key, the rate limiter).
            expect(count(array_filter(explode(',', trim($scope, '{}')))))->toBeLessThanOrEqual(1);
        }
        $inSource = array_values(array_filter($writes, fn (array $w) => $w[0] === '{'.$this->ws['id'].'}'));
        expect($inSource)->not->toBeEmpty();
        foreach ($inSource as [, $sql]) {
            expect($sql)->toMatch('/^\s*insert into "?(audit_logs|outbox)"?/i');
        }
        expect(array_filter($writes, fn (array $w) => $w[0] === '{'.$this->target['id'].'}'))->not->toBeEmpty();
    });

    it('retries the source\'s copied_out row from the queue when writing it fails; its request id is not the target\'s', function () {
        $original = cwTask($this, ['title' => 'Audit']);
        $real = app(AuditLog::class);
        app()->instance(AuditLog::class, new class($real) implements AuditLog
        {
            private int $failures = 1;

            public function __construct(private readonly AuditLog $inner) {}

            public function record(string $action, ?string $workspaceId, ?string $subjectType = null, ?string $subjectId = null, ?array $before = null, ?array $after = null, ?string $actorSub = null): void
            {
                if ($action === 'task.copied_out' && $this->failures-- > 0) {
                    throw new RuntimeException('audit down');
                }
                $this->inner->record($action, $workspaceId, $subjectType, $subjectId, $before, $after, $actorSub);
            }
        });

        $copy = cwCopy($this, $original['id'])->assertCreated();
        app()->forgetInstance(AuditLog::class);

        $out = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'task.copied_out')->where('subject_id', $original['id'])->get());
        $in = Api::inScope($this->target, $this->targetOwner, fn () => DB::table('audit_logs')->where('action', 'task.copied_in')->where('subject_id', $copy->json('data.id'))->first());
        expect($out)->toHaveCount(1)
            ->and(json_decode((string) $out[0]->after, true))->toBe(['tasks' => 1, 'options' => ['subtasks', 'description', 'labels', 'custom_fields', 'due_dates']])
            ->and($out[0]->request_id)->not->toBe($in->request_id);
    });

    it('rolls the target back when its write fails: nothing is created, the source has no copied_out row', function () {
        $original = cwTask($this, ['title' => 'Fails']);
        app()->instance(WorkspaceScope::class, new class(app(WorkspaceScope::class), $this->target['id']) implements WorkspaceScope
        {
            public function __construct(private readonly WorkspaceScope $inner, private readonly string $target) {}

            public function run(WorkspaceContext $context, Closure $callback): mixed
            {
                return $this->inner->run($context, $context->workspaceId === $this->target
                    ? function () use ($callback) {
                        $callback();
                        throw new RuntimeException('boom');
                    }
                    : $callback);
            }

            public function runOn(string $connection, WorkspaceContext $context, Closure $callback): mixed
            {
                return $this->inner->runOn($connection, $context, $callback);
            }
        });
        $this->withoutExceptionHandling();

        expect(fn () => cwCopy($this, $original['id']))->toThrow(RuntimeException::class);
        app()->forgetInstance(WorkspaceScope::class);
        expect(Api::inScope($this->target, $this->targetOwner, fn () => DB::table('tasks')->where('title', 'Fails')->count()))->toBe(0)
            ->and(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('action', 'task.copied_out')->count()))->toBe(0);
    });
});

describe('the dialog\'s lists — M7.13', function () {
    it('lists the target\'s projects with whether a task may be added, and their sections', function () {
        $this->actingAs(Api::user($this->targetOwner));
        $viewOnly = $this->postJson(Api::url($this->target, 'projects'), ['name' => 'Ops board', 'visibility' => 'private'], Api::key())->json('data');
        $this->postJson(Api::url($this->target, 'projects'), ['name' => 'Hidden', 'visibility' => 'private'], Api::key());
        Api::addToProject($this->target, $this->targetOwner, $viewOnly['id'], $this->t['member'], 'viewer');
        $this->actingAs(Api::user($this->t['member']));

        $list = collect($this->getJson(Api::url($this->target, 'copy-destinations'))->assertOk()->json('projects'))->keyBy('name');

        expect($list->keys()->sort()->values()->all())->toBe(['Ops board', 'Q1 launches'])
            ->and($list['Ops board']['can_add'])->toBeFalse()
            ->and($list['Q1 launches']['can_add'])->toBeTrue()
            ->and(array_column($list['Q1 launches']['sections'], 'name'))->toBe(array_keys($this->destinationSections));
    });
});
