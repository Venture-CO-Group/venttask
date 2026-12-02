<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.5 T6 (spec 23.5; Figma 143:22216, 143:22557, 143:22798 + dev notes): project and task
 * templates — save, apply (one transactional Action, Idempotency-Key, Undo), visibility (workspace /
 * personal), private sources, the stored text re-checked on apply, never across workspaces.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 09:00:00');
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
});

afterEach(fn () => Carbon::setTestNow());

function tplDoc(array $content): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];
}

/** A project of $as with two sections, tasks with dates / subtasks / labels / a select field, and a card default. */
function tplProject(object $test, string $as, string $visibility = 'workspace'): array
{
    $ws = $test->ws;
    $test->actingAs(Api::user($test->t[$as]));
    $project = $test->postJson(Api::url($ws, 'projects'), ['name' => 'Website relaunch', 'visibility' => $visibility, 'color' => 'task'], Api::key())->assertCreated()->json('data');
    $s1 = $test->postJson(Api::url($ws, "projects/{$project['id']}/sections"), ['name' => 'Design'], Api::key())->json('data.id');
    $s2 = $test->postJson(Api::url($ws, "projects/{$project['id']}/sections"), ['name' => 'Go live'], Api::key())->json('data.id');
    $sitemap = $test->postJson(Api::url($ws, 'tasks'), [
        'title' => 'Sitemap', 'project_id' => $project['id'], 'section_id' => $s1, 'start_on' => '2026-11-10', 'due_on' => '2026-11-12',
        'assignee_sub' => $test->t[$as], 'priority' => 'high',
    ], Api::key())->json('data');
    $test->patchJson(Api::url($ws, "tasks/{$sitemap['id']}"), ['description' => tplDoc([
        ['type' => 'text', 'text' => 'Ask '], ['type' => 'mention', 'attrs' => ['id' => $test->t['member2'], 'label' => 'Mia']], ['type' => 'text', 'text' => ' first'],
    ])], Api::ifMatchDescription(1, 1))->assertOk();
    $test->postJson(Api::url($ws, 'tasks'), ['title' => 'Pages', 'parent_id' => $sitemap['id'], 'due_on' => '2026-11-14'], Api::key())->assertCreated();
    $test->postJson(Api::url($ws, 'tasks'), ['title' => 'Redirects', 'parent_id' => $sitemap['id']], Api::key())->assertCreated();
    $launch = $test->postJson(Api::url($ws, 'tasks'), ['title' => 'Launch', 'type' => 'milestone', 'project_id' => $project['id'], 'section_id' => $s2, 'due_at' => '2026-12-14T15:30:00Z'], Api::key())->json('data');
    $ok = $test->postJson(Api::url($ws, 'tasks'), ['title' => 'Client sign-off', 'type' => 'approval', 'project_id' => $project['id'], 'section_id' => $s2], Api::key())->json('data');
    // A comment and logged time never travel.
    $test->postJson(Api::url($ws, "tasks/{$sitemap['id']}/comments"), ['body' => tplDoc([['type' => 'text', 'text' => 'Secret chat']])], Api::key())->assertCreated();
    $test->postJson(Api::url($ws, "tasks/{$sitemap['id']}/time-entries"), ['minutes' => 30], Api::key())->assertCreated();

    $field = (string) Str::ulid();
    $option = (string) Str::ulid();
    $label = (string) Str::ulid();
    $label = Api::inScope($ws, $test->t[$as], function () use ($ws, $project, $field, $option, $label, $sitemap, $test, $as): string {
        DB::table('custom_fields')->insert(['id' => $field, 'workspace_id' => $ws['id'], 'project_id' => $project['id'], 'name' => 'Channel', 'type' => 'select', 'position' => 'a0', 'show_on_cards' => true, 'created_by' => $test->t[$as], 'created_at' => now(), 'updated_at' => now()]);
        DB::table('custom_field_options')->insert(['id' => $option, 'workspace_id' => $ws['id'], 'field_id' => $field, 'name' => 'Web', 'color' => 'mail', 'position' => 'a0', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('task_field_values')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws['id'], 'task_id' => $sitemap['id'], 'field_id' => $field, 'option_id' => $option, 'created_at' => now(), 'updated_at' => now()]);
        $known = DB::table('labels')->where('name', 'Copy')->whereNull('deleted_at')->value('id');
        if ($known !== null) {
            $label = (string) $known;
        } else {
            DB::table('labels')->insert(['id' => $label, 'workspace_id' => $ws['id'], 'name' => 'Copy', 'color' => 'sign', 'created_by' => $test->t[$as], 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('task_labels')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $ws['id'], 'task_id' => $sitemap['id'], 'label_id' => $label, 'created_at' => now()]);
        DB::table('projects')->where('id', $project['id'])->update(['card_defaults' => json_encode(['files' => false, 'fields' => [$field]]), 'default_view' => 'board']);

        return $label;
    });

    return ['project' => $project, 'sections' => [$s1, $s2], 'sitemap' => $sitemap, 'launch' => $launch, 'approval' => $ok, 'field' => $field, 'label' => $label];
}

function tplSave(object $test, string $projectId, array $body = []): TestResponse
{
    return $test->postJson(Api::url($test->ws, "projects/{$projectId}/templates"), ['name' => 'Website launch', 'scope' => 'personal', ...$body], Api::key());
}

/** @return array<string, mixed> the new project's board */
function tplBoard(object $test, string $projectId): array
{
    return $test->getJson(Api::url($test->ws, "projects/{$projectId}/tasks"))->assertOk()->json();
}

describe('save a project as a template — M6.5', function () {
    it('keeps sections, tasks, subtasks, day offsets, fields, labels, types and the card — never people, comments or time', function () {
        $src = tplProject($this, 'member');
        $summary = $this->getJson(Api::url($this->ws, "projects/{$src['project']['id']}/template-summary"))->assertOk()->json('data');
        expect($summary)->toMatchArray(['sections' => 2, 'tasks' => 3, 'subtasks' => 2, 'last_day' => 34, 'private' => false, 'can_share' => false]);

        $template = tplSave($this, $src['project']['id'], ['description' => 'Sitemap → go-live'])->assertCreated()->json('data');
        expect($template)->toMatchArray(['kind' => 'project', 'scope' => 'personal', 'name' => 'Website launch', 'sections' => 2, 'tasks' => 3, 'subtasks' => 2, 'mine' => true, 'can_manage' => true])
            ->and($template['preview']['sections'])->toBe(['Design', 'Go live']);

        $payload = Api::inScope($this->ws, $this->t['member'], fn () => json_decode((string) DB::table('project_templates')->where('id', $template['id'])->value('payload'), true));
        $json = json_encode($payload);
        expect($json)->not->toContain($this->t['member'])->not->toContain($this->t['member2'])->not->toContain('Secret chat')->not->toContain('assignee')
            ->and($payload['sections'][0]['tasks'][0])->toMatchArray(['title' => 'Sitemap', 'priority' => 'high', 'start' => 0, 'due' => 2, 'labels' => ['Copy']])
            ->and($payload['sections'][0]['tasks'][0]['values'])->toBe([['field' => 'f1', 'options' => ['Web']]])
            ->and($payload['sections'][0]['tasks'][0]['subtasks'][0])->toMatchArray(['title' => 'Pages', 'due' => 4])
            ->and($payload['sections'][1]['tasks'][0])->toMatchArray(['type' => 'milestone', 'due' => 34, 'due_time' => '15:30'])
            ->and($payload['card_defaults'])->toBe(['files' => false, 'fields' => ['f1']])
            ->and($payload['default_view'])->toBe('board')
            // The mention became words: nobody is notified, nobody is named by id.
            ->and(collect($payload['sections'][0]['tasks'][0]['description']['content'][0]['content'])->pluck('text')->implode(''))->toBe('Ask @Mia first')
            ->and(collect($payload['sections'][0]['tasks'][0]['description']['content'][0]['content'])->pluck('type')->unique()->all())->toBe(['text']);
    });

    it('leaves out what was switched off: descriptions, dates, subtasks, fields', function () {
        $src = tplProject($this, 'member');
        $template = tplSave($this, $src['project']['id'], ['include' => ['descriptions' => false, 'dates' => false, 'subtasks' => false, 'fields' => false, 'card' => false]])->assertCreated()->json('data');
        $payload = Api::inScope($this->ws, $this->t['member'], fn () => json_decode((string) DB::table('project_templates')->where('id', $template['id'])->value('payload'), true));
        $sitemap = $payload['sections'][0]['tasks'][0];

        expect($sitemap)->toMatchArray(['description' => null, 'start' => null, 'due' => null, 'subtasks' => [], 'labels' => [], 'values' => []])
            ->and($payload['sections'][1]['tasks'][0]['type'])->toBe('task')
            ->and($payload['fields'])->toBe([])
            ->and($payload)->not->toHaveKey('card_defaults');
    });

    it('lets only owners and admins share with the workspace; a private project stays a personal template', function () {
        $src = tplProject($this, 'member');
        tplSave($this, $src['project']['id'], ['scope' => 'workspace'])->assertForbidden();

        $this->actingAs(Api::user($this->t['admin']));
        tplSave($this, $src['project']['id'], ['scope' => 'workspace'])->assertCreated()->assertJsonPath('data.scope', 'workspace');

        $private = tplProject($this, 'owner', 'private');
        expect($this->getJson(Api::url($this->ws, "projects/{$private['project']['id']}/template-summary"))->json('data'))->toMatchArray(['private' => true, 'can_share' => false]);
        tplSave($this, $private['project']['id'], ['scope' => 'workspace'])->assertStatus(422)->assertJsonPath('code', 'template_private_source');
        tplSave($this, $private['project']['id'], ['scope' => 'personal'])->assertCreated();
    });

    it('answers 404 for a project the person cannot see — before any validation', function () {
        $private = tplProject($this, 'owner', 'private');
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "projects/{$private['project']['id']}/templates"), [], Api::key())->assertNotFound();
        $this->getJson(Api::url($this->ws, "projects/{$private['project']['id']}/template-summary"))->assertNotFound();
    });

    it('refuses a template above 500 tasks', function () {
        $src = tplProject($this, 'member');
        Api::inScope($this->ws, $this->t['member'], function () use ($src): void {
            $rows = [];
            for ($i = 0; $i < 500; $i++) {
                $id = (string) Str::ulid();
                $rows[] = ['id' => $id, 'workspace_id' => $this->ws['id'], 'root_id' => $src['sitemap']['id'], 'parent_id' => $src['sitemap']['id'], 'title' => "Sub {$i}", 'position' => sprintf('b%04d', $i), 'created_by' => $this->t['member'], 'created_at' => now(), 'updated_at' => now()];
            }
            DB::table('tasks')->insert($rows);
        });
        tplSave($this, $src['project']['id'])->assertStatus(422)->assertJsonPath('code', 'template_too_large');
    });
});

describe('new project from a template — M6.5', function () {
    it('maps the day offsets onto the chosen start date, in one transaction, with an Undo', function () {
        $src = tplProject($this, 'member');
        $template = tplSave($this, $src['project']['id'])->json('data');
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => 'America/Mexico_City']);

        $res = $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $template['id'], 'start_on' => '2027-01-04'], Api::key())->assertCreated();
        $project = $res->json('data');
        expect($project)->toMatchArray(['name' => 'Website launch', 'role' => 'admin', 'default_view' => 'board'])->and($res->json('undo_token'))->toBeString();

        $board = tplBoard($this, $project['id']);
        $byTitle = collect($board['data'])->keyBy('title');
        expect(collect($board['sections'])->pluck('name')->all())->toBe(['Design', 'Go live'])
            ->and($byTitle['Sitemap'])->toMatchArray(['start_on' => '2027-01-04', 'due_on' => '2027-01-06', 'assignee_sub' => null, 'priority' => 'high', 'completed' => false])
            ->and($byTitle['Launch']['type'])->toBe('milestone')
            // Saved as "day 34, 15:30" by a UTC saver; the Mexico City applier gets 15:30 in their own zone.
            ->and($byTitle['Launch']['due_at'])->toBe('2027-02-07T21:30:00Z')
            ->and($byTitle['Client sign-off']['approval_status'])->toBe('pending');

        $sitemap = $this->getJson(Api::url($this->ws, "tasks/{$byTitle['Sitemap']['id']}"))->assertOk()->json('data');
        expect(collect($sitemap['description']['content'][0]['content'])->pluck('text')->implode(''))->toBe('Ask @Mia first')
            ->and(json_encode($sitemap['description']))->not->toContain('mention')
            ->and(collect($this->getJson(Api::url($this->ws, "tasks/{$sitemap['id']}/subtasks"))->json('data'))->pluck('title')->all())->toBe(['Pages', 'Redirects']);

        $extras = $this->getJson(Api::url($this->ws, "projects/{$project['id']}/extras"))->assertOk()->json('data');
        expect(collect($extras['fields'])->pluck('name')->all())->toBe(['Channel']);
        $newField = $extras['fields'][0]['id'];
        expect($newField)->not->toBe($src['field']);
        $card = Api::inScope($this->ws, $this->t['member'], fn () => json_decode((string) DB::table('projects')->where('id', $project['id'])->value('card_defaults'), true));
        expect($card)->toBe(['files' => false, 'fields' => [$newField]]);
        // The label exists already: it is used, not duplicated; no comment, no time came along.
        Api::inScope($this->ws, $this->t['member'], function () use ($byTitle, $src): void {
            expect(DB::table('labels')->where('name', 'Copy')->count())->toBe(1)
                ->and(DB::table('task_labels')->where('task_id', $byTitle['Sitemap']['id'])->value('label_id'))->toBe($src['label'])
                ->and(DB::table('comments')->where('task_id', $byTitle['Sitemap']['id'])->count())->toBe(0)
                ->and(DB::table('time_entries')->where('task_id', $byTitle['Sitemap']['id'])->count())->toBe(0);
        });

        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertSuccessful();
        $this->getJson(Api::url($this->ws, "projects/{$project['id']}"))->assertNotFound();
    });

    it('starts from today without a start date, and a Venture starter goes the same way', function () {
        $src = tplProject($this, 'member');
        $template = tplSave($this, $src['project']['id'])->json('data');
        $project = $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $template['id'], 'name' => 'Relaunch 2'], Api::key())->assertCreated()->json('data');
        expect($project['name'])->toBe('Relaunch 2')
            ->and(collect(tplBoard($this, $project['id'])['data'])->firstWhere('title', 'Sitemap')['due_on'])->toBe('2026-12-03');

        $starter = $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => 'starter:kanban'], Api::key())->assertCreated()->json('data');
        $board = tplBoard($this, $starter['id']);
        expect($starter['name'])->toBe('Kanban')
            ->and(collect($board['sections'])->pluck('name')->all())->toBe(['To do', 'In progress', 'Done'])
            ->and(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('projects')->where('id', $starter['id'])->value('template')))->toBe('kanban');
        $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => 'starter:nope'], Api::key())->assertNotFound();
    });

    it('keeps a timed due date at its local time of day in every time zone', function (string $zone, string $expected) {
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => 'Europe/Budapest']);
        $src = tplProject($this, 'member'); // "Launch" is due 2026-12-14 15:30Z = 16:30 in Budapest, day 34
        $template = tplSave($this, $src['project']['id'])->json('data');
        DB::table('user_profiles')->where('sub', $this->t['member'])->update(['timezone' => $zone]);

        $project = $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $template['id'], 'start_on' => '2027-01-04'], Api::key())->assertCreated()->json('data');
        expect(collect(tplBoard($this, $project['id'])['data'])->firstWhere('title', 'Launch')['due_at'])->toBe($expected);
    })->with([
        'Europe/Budapest' => ['Europe/Budapest', '2027-02-07T15:30:00Z'],
        'UTC' => ['UTC', '2027-02-07T16:30:00Z'],
        'America/Mexico_City' => ['America/Mexico_City', '2027-02-07T22:30:00Z'],
    ]);

    it('creates one project for one Idempotency-Key', function () {
        $key = Api::key();
        $first = $this->actingAs(Api::user($this->t['member']))->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => 'starter:weekly'], $key)->assertCreated()->json('data.id');
        $again = $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => 'starter:weekly'], $key)->json('data.id');
        expect($again)->toBe($first)
            ->and(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('projects')->where('template', 'weekly')->count()))->toBe(1);
    });

    it('takes away the labels it made with its Undo', function () {
        $src = tplProject($this, 'member');
        $template = tplSave($this, $src['project']['id'])->json('data');
        Api::inScope($this->ws, $this->t['member'], fn () => DB::table('labels')->where('id', $src['label'])->update(['deleted_at' => now()]));
        $res = $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $template['id']], Api::key())->assertCreated();
        $made = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('labels')->where('name', 'Copy')->whereNull('deleted_at')->value('id'));
        expect($made)->not->toBeNull();

        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertSuccessful();
        expect(Api::inScope($this->ws, $this->t['member'], fn () => DB::table('labels')->where('id', $made)->value('deleted_at')))->not->toBeNull();
    });

    it('re-checks a stored payload on apply: unknown nodes, raw HTML and foreign task links never land', function () {
        $id = (string) Str::ulid();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_templates')->insert([
            'id' => $id, 'workspace_id' => $this->ws['id'], 'kind' => 'project', 'scope' => 'workspace', 'owner_sub' => $this->t['owner'], 'name' => 'Tampered', 'version' => 1,
            'payload' => json_encode(['v' => 1, 'sections' => [['name' => 'A', 'tasks' => [
                ['title' => 'Bad', 'assignee_sub' => $this->t['owner'], 'description' => ['type' => 'doc', 'content' => [['type' => 'html', 'text' => '<script>x</script>']]]],
                ['title' => 'Link', 'description' => tplDoc([['type' => 'text', 'text' => 'see '], ['type' => 'taskRef', 'attrs' => ['id' => (string) Str::ulid(), 'workspace' => (string) Str::ulid()]]])],
            ]]]]),
            'preview' => '{"sections":[],"tasks":[]}', 'created_at' => now(), 'updated_at' => now(),
        ]));
        $project = $this->actingAs(Api::user($this->t['member']))->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $id], Api::key())->assertCreated()->json('data');
        $tasks = collect(tplBoard($this, $project['id'])['data'])->keyBy('title');

        expect($tasks['Bad']['assignee_sub'])->toBeNull();
        $bad = $this->getJson(Api::url($this->ws, "tasks/{$tasks['Bad']['id']}"))->json('data');
        $link = $this->getJson(Api::url($this->ws, "tasks/{$tasks['Link']['id']}"))->json('data');
        expect($bad['description'])->toBeNull()
            ->and(json_encode($link['description']))->not->toContain('taskRef');
    });
});

describe('visibility — M6.5', function () {
    it('shows workspace templates to members, a personal one only to its owner (404 for anyone else), nothing to guests', function () {
        $src = tplProject($this, 'owner');
        $this->actingAs(Api::user($this->t['owner']));
        $shared = tplSave($this, $src['project']['id'], ['scope' => 'workspace', 'name' => 'Shared'])->json('data');
        $mine = tplSave($this, $src['project']['id'], ['name' => 'Owner only'])->json('data');

        $this->actingAs(Api::user($this->t['member']));
        $list = $this->getJson(Api::url($this->ws, 'project-templates'))->assertOk()->json();
        expect(collect($list['data'])->pluck('name')->all())->toBe(['Shared'])
            ->and($list['data'][0])->toMatchArray(['mine' => false, 'can_manage' => false])
            ->and(collect($list['starters'])->pluck('id')->all())->toBe(['starter:kanban', 'starter:weekly', 'starter:client', 'starter:grant']);
        $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $mine['id']], Api::key())->assertNotFound();
        $this->patchJson(Api::url($this->ws, "project-templates/{$mine['id']}"), ['name' => 'Taken'])->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "project-templates/{$mine['id']}"))->assertNotFound();
        $this->patchJson(Api::url($this->ws, "project-templates/{$shared['id']}"), ['name' => 'Taken'])->assertForbidden();
        $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $shared['id']], Api::key())->assertCreated();

        $this->actingAs(Api::user($this->t['guest']));
        $this->getJson(Api::url($this->ws, 'project-templates'))->assertForbidden();
        $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $shared['id']], Api::key())->assertForbidden();
    });

    it('never reaches another workspace: its template is 404 here, even by id', function () {
        $other = Tenancy::workspace('Bravo', [$this->t['member'] => 'owner']);
        $src = $this->actingAs(Api::user($this->t['member']))->postJson(Api::url($other, 'projects'), ['name' => 'Bravo'], Api::key())->json('data');
        $foreign = $this->postJson(Api::url($other, "projects/{$src['id']}/templates"), ['name' => 'Bravo template', 'scope' => 'workspace'], Api::key())->assertCreated()->json('data');

        $this->postJson(Api::url($this->ws, 'projects/from-template'), ['template' => $foreign['id']], Api::key())->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "project-templates/{$foreign['id']}"))->assertNotFound();
        expect(collect($this->getJson(Api::url($this->ws, 'project-templates'))->json('data'))->pluck('id')->all())->not->toContain($foreign['id']);
    });

    it('renames and deletes with an Undo', function () {
        $src = tplProject($this, 'member');
        $template = tplSave($this, $src['project']['id'])->json('data');
        $this->patchJson(Api::url($this->ws, "project-templates/{$template['id']}"), ['name' => 'Launch kit', 'description' => 'Ready to go'])->assertOk()->assertJsonPath('data.name', 'Launch kit');

        $undo = $this->deleteJson(Api::url($this->ws, "project-templates/{$template['id']}"))->assertOk()->json('undo_token');
        expect($this->getJson(Api::url($this->ws, 'project-templates'))->json('data'))->toBe([]);
        $this->postJson("/api/v1/undo/{$undo}")->assertSuccessful();
        expect(collect($this->getJson(Api::url($this->ws, 'project-templates'))->json('data'))->pluck('name')->all())->toBe(['Launch kit']);
    });
});

describe('task templates — M6.5', function () {
    it('saves a task with its subtasks and applies it at the top of a section, relative to today, with an Undo', function () {
        $src = tplProject($this, 'member');
        $template = $this->postJson(Api::url($this->ws, "tasks/{$src['sitemap']['id']}/templates"), ['name' => 'Bug report', 'scope' => 'personal'], Api::key())
            ->assertCreated()->json('data');
        expect($template)->toMatchArray(['kind' => 'task', 'title' => 'Sitemap', 'type' => 'task', 'subtasks' => 2]);
        expect(collect($this->getJson(Api::url($this->ws, 'project-templates?kind=task'))->json('data'))->pluck('name')->all())->toBe(['Bug report']);

        // Into another project, which has a "Channel" select but not the option and no other fields.
        $target = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Target', 'template' => 'kanban'], Api::key())->json('data');
        $section = tplBoard($this, $target['id'])['sections'][1]['id'];
        $this->postJson(Api::url($this->ws, "projects/{$target['id']}/fields"), ['name' => 'Channel', 'type' => 'select', 'options' => [['name' => 'Web']]], Api::key())->assertCreated();
        $existing = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Already here', 'project_id' => $target['id'], 'section_id' => $section], Api::key())->json('data');

        $res = $this->postJson(Api::url($this->ws, "projects/{$target['id']}/apply-template"), ['template_id' => $template['id'], 'section_id' => $section], Api::key())->assertCreated();
        $taskId = $res->json('data.task_id');
        $board = tplBoard($this, $target['id']);
        $inSection = collect($board['data'])->where('section_id', $section)->pluck('title')->values()->all();
        expect($inSection)->toBe(['Sitemap', 'Already here'])
            // M6.10 (Figma 156:26299 dev note 4): the dates are day offsets from the day it was saved.
            ->and(collect($board['data'])->firstWhere('id', $taskId))->toMatchArray(['start_on' => '2026-11-10', 'due_on' => '2026-11-12', 'assignee_sub' => null]);
        $extras = $this->getJson(Api::url($this->ws, "tasks/{$taskId}/extras"))->assertOk()->json('data');
        expect(json_encode($extras))->toContain('Web');

        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertSuccessful();
        expect(collect(tplBoard($this, $target['id'])['data'])->pluck('id')->all())->not->toContain($taskId)->toContain($existing['id']);
    });

    it('does not undo over someone else\'s later change (409)', function () {
        $src = tplProject($this, 'member');
        $template = $this->postJson(Api::url($this->ws, "tasks/{$src['launch']['id']}/templates"), ['name' => 'Milestone', 'scope' => 'personal'], Api::key())->json('data');
        $res = $this->postJson(Api::url($this->ws, "projects/{$src['project']['id']}/apply-template"), ['template_id' => $template['id']], Api::key())->assertCreated();
        $this->patchJson(Api::url($this->ws, 'tasks/'.$res->json('data.task_id')), ['title' => 'Renamed'], Api::ifMatch(1))->assertOk();

        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertStatus(409);
    });

    it('lets editors apply, refuses commenters, and keeps a private-only task out of the workspace templates', function () {
        $src = tplProject($this, 'owner', 'private');
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, "tasks/{$src['sitemap']['id']}/templates"), ['name' => 'X', 'scope' => 'workspace'], Api::key())
            ->assertStatus(422)->assertJsonPath('code', 'template_private_source');
        $open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open'], Api::key())->json('data');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Checklist', 'project_id' => $open['id']], Api::key())->json('data');
        $template = $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/templates"), ['name' => 'Checklist', 'scope' => 'workspace'], Api::key())->assertCreated()->json('data');

        Api::addToProject($this->ws, $this->t['owner'], $src['project']['id'], $this->t['member'], 'commenter');
        Api::addToProject($this->ws, $this->t['owner'], $src['project']['id'], $this->t['member2'], 'editor');
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "projects/{$src['project']['id']}/apply-template"), ['template_id' => $template['id']], Api::key())->assertForbidden();
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "projects/{$src['project']['id']}/apply-template"), ['template_id' => $template['id']], Api::key())->assertCreated();
        $this->postJson(Api::url($this->ws, "projects/{$src['project']['id']}/apply-template"), ['template_id' => $template['id'], 'section_id' => (string) Str::ulid()], Api::key())->assertNotFound();
    });
});
