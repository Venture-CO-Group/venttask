<?php

declare(strict_types=1);

use App\Modules\Tasks\Domain\Assistant\AssistantRequest;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use App\Modules\Tasks\Infrastructure\Assistant\NullClaudeAssistant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api;
use Tests\Support\FakeClaudeAssistant;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.9 (ADR-0016; Figma 148:24987, 148:25288, 146:24278 + dev notes): "Ask ventTask". The model only
 * proposes tool calls (the Fake assistant answers with recorded plans); the server checks every
 * argument and every id against what the person may see and do, shows a plan, and saves NOTHING
 * until Apply — one transaction through the existing Actions (If-Match, policies, audit), one Undo
 * for the whole plan, one timeline line per task. Off by default per workspace, a monthly quota,
 * rate limits, at most 50 changes, logs and the ai_requests table without content.
 */
beforeEach(function () {
    $this->ai = new FakeClaudeAssistant;
    app()->instance(ClaudeAssistant::class, $this->ai);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'], Api::key())->assertCreated()->json('data');
    $this->section = (string) $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/sections"), ['name' => 'In progress'], Api::key())->assertCreated()->json('data.id');
    $this->hero = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Review homepage hero copy', 'project_id' => $this->project['id'], 'due_on' => '2026-12-03'], Api::key())->assertCreated()->json('data');
    $this->translate = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Translate landing', 'project_id' => $this->project['id'], 'assignee_sub' => $this->t['member2']], Api::key())->assertCreated()->json('data');
    foreach (['member', 'member2'] as $who) {
        Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t[$who], 'editor');
    }
    $this->patchJson(Api::url($this->ws, 'workspace-integrations/ai'), ['enabled' => true])->assertOk();
    RateLimiter::clear('ai:user:'.$this->t['owner']);
    RateLimiter::clear('ai:user:'.$this->t['member']);
    RateLimiter::clear('ai:workspace:'.$this->ws['id']);
});

/** Reads as the owner inside the workspace scope (RLS: outside it, nothing is visible). */
function aiDb(object $test, Closure $read): mixed
{
    return Api::inScope($test->ws, $test->t['owner'], $read);
}

function aiPlan(object $test, string $prompt = 'Plan the event', ?string $as = null, string $locale = 'en'): TestResponse
{
    $test->actingAs(Api::user($as ?? $test->t['owner']));

    return $test->postJson(Api::url($test->ws, 'assistant/plan'), ['prompt' => $prompt, 'locale' => $locale], Api::key());
}

/** @param  list<int>|null  $selected  null = every ready line */
function aiApply(object $test, TestResponse $plan, ?array $selected = null, array $picks = [], ?string $as = null): TestResponse
{
    $test->actingAs(Api::user($as ?? $test->t['owner']));
    $lines = $plan->json('data.lines');
    $selected ??= array_values(array_map(fn (array $l): int => $l['i'], array_filter($lines, fn (array $l): bool => $l['status'] === 'ready')));

    return $test->postJson(Api::url($test->ws, 'assistant/requests/'.$plan->json('data.request_id').'/apply'), [
        'lines' => array_map(fn (array $l): array => ['op' => $l['op'], 'args' => $l['args']], $lines),
        'selected' => $selected,
        'picks' => (object) $picks,
    ], Api::key());
}

/** The roma heritage day of Figma 148:24987: a project from scratch, sections, tasks, a subtask, an unknown person. */
function aiEventPlan(object $test): array
{
    return [
        ['name' => 'create_project', 'input' => ['ref' => 'p1', 'name' => 'Roma heritage day — Pécs', 'start_on' => '2026-12-01']],
        ['name' => 'create_section', 'input' => ['ref' => 's1', 'project_ref' => 'p1', 'name' => 'Venue']],
        ['name' => 'create_section', 'input' => ['ref' => 's2', 'project_ref' => 'p1', 'name' => 'Press']],
        ['name' => 'create_task', 'input' => ['ref' => 't1', 'project_ref' => 'p1', 'section_ref' => 's1', 'title' => 'Book venue', 'assignee_sub' => $test->t['member'], 'due_on' => '2026-12-04']],
        ['name' => 'create_task', 'input' => ['ref' => 't2', 'project_ref' => 'p1', 'section_ref' => 's2', 'title' => 'Press release', 'unknown_assignee' => 'Dóra', 'due_on' => '2026-12-09']],
        ['name' => 'create_task', 'input' => ['ref' => 't3', 'project_ref' => 'p1', 'title' => 'Event day', 'type' => 'milestone', 'due_on' => '2026-12-11']],
        ['name' => 'add_subtasks', 'input' => ['parent_ref' => 't1', 'titles' => ['Sign the hall contract']]],
    ];
}

describe('switch, roles, driver (146:24278 dev note 2)', function () {
    it('is off by default: no plan until an owner or admin turns it on', function () {
        $this->patchJson(Api::url($this->ws, 'workspace-integrations/ai'), ['enabled' => false])->assertOk();

        aiPlan($this)->assertForbidden()->assertJsonPath('code', 'ai_disabled');
        expect($this->ai->requests)->toBe([]);

        $this->actingAs(Api::user($this->t['member']))->patchJson(Api::url($this->ws, 'workspace-integrations/ai'), ['enabled' => true])->assertForbidden();
        $this->actingAs(Api::user($this->t['admin']))->patchJson(Api::url($this->ws, 'workspace-integrations/ai'), ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->patchJson(Api::url($this->ws, 'workspace-integrations/ai'), ['allowed_domains' => ['x.com']])->assertUnprocessable();
    });

    it('shows the switch with the month\'s requests against the quota, and the shell knows', function () {
        $this->ai->willPlan(aiEventPlan($this));
        aiPlan($this)->assertOk();

        $this->getJson(Api::url($this->ws, 'workspace-integrations'))->assertOk()
            ->assertJsonPath('data.ai', ['enabled' => true, 'available' => true, 'used' => 1, 'quota' => 500]);
        $this->get('/w/'.$this->ws['slug'])->assertInertia(fn ($page) => $page->where('shell.ai', true));
        $this->actingAs(Api::user($this->t['guest']))->get('/w/'.$this->ws['slug'])->assertInertia(fn ($page) => $page->where('shell.ai', false));
    });

    it('shows Workspace settings → AI: the switch, this month\'s and today\'s requests against both quotas (extra 7)', function () {
        config(['venttask.ai.daily_requests' => 40, 'venttask.ai.monthly_requests' => 500]);
        $this->travelTo(new DateTimeImmutable('2026-12-01 22:00:00', new DateTimeZone('UTC')));
        $this->ai->willPlan(aiEventPlan($this));
        aiPlan($this)->assertOk();

        $this->get('/w/'.$this->ws['slug'].'/settings/ai')->assertOk()->assertInertia(fn ($page) => $page->component('Settings/Ai'));
        $this->getJson(Api::url($this->ws, 'assistant/settings'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data', [
                'can_manage' => true, 'enabled' => true, 'available' => true,
                'month' => ['used' => 1, 'quota' => 500, 'resets_at' => '2027-01-01T00:00:00+00:00'],
                'day' => ['used' => 1, 'quota' => 40, 'resets_at' => '2026-12-02T00:00:00+00:00'],
            ]);
        $this->actingAs(Api::user($this->t['member']))->getJson(Api::url($this->ws, 'assistant/settings'))->assertOk()->assertJsonPath('data.can_manage', false);
        $this->actingAs(Api::user($this->t['guest']))->getJson(Api::url($this->ws, 'assistant/settings'))->assertNotFound();
        $this->get('/w/'.$this->ws['slug'].'/settings/ai')->assertNotFound();
    });

    it('is not for guests', function () {
        aiPlan($this, as: $this->t['guest'])->assertForbidden();
    });

    it('says it is not set up while the Null driver is bound (CLAUDE_LIVE off, H44)', function () {
        app()->instance(ClaudeAssistant::class, new NullClaudeAssistant);

        aiPlan($this)->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');
        expect(aiDb($this, fn () => DB::table('ai_requests')->count()))->toBe(0);
    });
});

describe('prompt → plan (148:24987)', function () {
    it('shows a checklist and saves nothing until Apply', function () {
        $this->ai->willPlan(aiEventPlan($this));
        $before = aiDb($this, fn () => DB::table('tasks')->count()) + aiDb($this, fn () => DB::table('projects')->count()) + aiDb($this, fn () => DB::table('sections')->count());

        $plan = aiPlan($this, 'Create a project for the Dec 11 roma heritage day in Pécs')->assertOk();

        expect(aiDb($this, fn () => DB::table('tasks')->count()) + aiDb($this, fn () => DB::table('projects')->count()) + aiDb($this, fn () => DB::table('sections')->count()))->toBe($before)
            ->and(array_column($plan->json('data.lines'), 'status'))->toBe(['ready', 'ready', 'ready', 'ready', 'unknown_person', 'ready', 'ready'])
            ->and($plan->json('data.lines.4.view.unknown_assignee'))->toBe('Dóra')
            ->and($plan->json('data.lines.3.view.assignee'))->toBe($this->t['member'])
            ->and($plan->json('data.lines.3.parent'))->toBe(1)
            ->and($plan->json('data.lines.6.parent'))->toBe(3)
            ->and($plan->json('data.people'))->toHaveKey($this->t['member']);
    });

    it('tells the "Pick a member" list who is in the line\'s project — subs only, no e-mail (162:26644)', function () {
        $this->ai->willPlan([
            ['name' => 'assign', 'input' => ['task_id' => $this->hero['id'], 'unknown_assignee' => 'Anna']],
            ['name' => 'create_task', 'input' => ['ref' => 't1', 'project_id' => $this->project['id'], 'title' => 'Translate the DE site', 'unknown_assignee' => 'Anna']],
        ]);

        $lines = aiPlan($this)->assertOk()->json('data.lines');

        expect(array_column($lines, 'status'))->toBe(['unknown_person', 'unknown_person']);
        foreach ($lines as $line) {
            expect($line['view']['project'])->toBe('Website relaunch')
                ->and($line['view']['in_project'])->toContain($this->t['member'], $this->t['member2'])
                ->and(json_encode($line))->not->toContain('@');
        }
    });

    it('never names or lists a private project the person cannot see, when the task also sits in it (closing review, security #2)', function () {
        // The owner's private project is older (its id sorts first); the task also sits in a public one the member edits.
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret merger', 'visibility' => 'private'], Api::key())->assertCreated()->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $secret['id'], $this->t['member2'], 'editor');
        $open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open board'], Api::key())->assertCreated()->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $open['id'], $this->t['member'], 'editor');
        $task = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Shared task', 'project_id' => $secret['id']], Api::key())->assertCreated()->json('data');
        $this->postJson(Api::url($this->ws, "tasks/{$task['id']}/projects"), ['project_id' => $open['id']], Api::key())->assertSuccessful();
        $this->ai->willPlan([
            ['name' => 'assign', 'input' => ['task_id' => $task['id'], 'unknown_assignee' => 'Anna']],
            ['name' => 'create_task', 'input' => ['parent_id' => $task['id'], 'title' => 'Draft', 'unknown_assignee' => 'Anna']],
        ]);

        $lines = aiPlan($this, as: $this->t['member'])->assertOk()->json('data.lines');
        foreach ($lines as $line) {
            expect(json_encode($line))->not->toContain('Secret merger')->not->toContain($secret['id']);
            expect($line['view']['in_project'] ?? [])->not->toContain($this->t['member2']);
        }
        expect($lines[0]['view']['project'])->toBe('Open board')
            ->and($lines[0]['view']['in_project'])->toContain($this->t['member']);
    });

    it('applies the kept lines in one go, with one Undo and one timeline line per task', function () {
        $this->ai->willPlan(aiEventPlan($this));
        $plan = aiPlan($this)->assertOk();

        // The unknown person: picked in the row ("No member called Dóra — pick one").
        $applied = aiApply($this, $plan, [0, 1, 2, 3, 4, 5, 6], [4 => $this->t['member2']])->assertOk()
            ->assertJsonPath('data.count', 7)->assertJsonStructure(['undo_token', 'undo_expires_at']);

        $project = (string) $applied->json('data.project_id');
        $tasks = aiDb($this, fn () => DB::table('tasks')->whereIn('title', ['Book venue', 'Press release', 'Event day', 'Sign the hall contract'])->get()->keyBy('title'));
        expect(aiDb($this, fn () => DB::table('projects')->where('id', $project)->value('name')))->toBe('Roma heritage day — Pécs')
            ->and(aiDb($this, fn () => DB::table('sections')->where('project_id', $project)->pluck('name')->all()))->toContain('Venue', 'Press')
            ->and($tasks)->toHaveCount(4)
            ->and($tasks['Press release']->assignee_sub)->toBe($this->t['member2'])
            ->and($tasks['Event day']->type)->toBe('milestone')
            ->and($tasks['Sign the hall contract']->parent_id)->toBe($tasks['Book venue']->id);

        $lines = aiDb($this, fn () => DB::table('activities')->where('task_id', $tasks['Book venue']->id)->get());
        expect($lines)->toHaveCount(1)
            ->and($lines[0]->kind)->toBe('assistant')
            ->and($lines[0]->actor_sub)->toBe($this->t['owner'])
            ->and(json_decode($lines[0]->data, true))->toMatchArray(['via' => 'ai', 'created' => true]);
        expect(aiDb($this, fn () => DB::table('ai_requests')->where('id', $plan->json('data.request_id'))->value('status')))->toBe('applied');

        // One Undo takes the whole plan back.
        $this->postJson('/api/v1/undo/'.$applied->json('undo_token'))->assertSuccessful();
        expect(aiDb($this, fn () => DB::table('projects')->where('id', $project)->value('deleted_at')))->not->toBeNull()
            ->and(aiDb($this, fn () => DB::table('ai_requests')->where('id', $plan->json('data.request_id'))->value('status')))->toBe('undone');
    });

    it('applies only what is ticked: a parent left out refuses its children', function () {
        $this->ai->willPlan(aiEventPlan($this));
        $plan = aiPlan($this)->assertOk();

        aiApply($this, $plan, [1, 3])->assertUnprocessable()->assertJsonPath('code', 'ai_plan_invalid');
        // An unknown person without a pick is not applicable either.
        aiApply($this, $plan, [0, 1, 4])->assertUnprocessable();
        expect(aiDb($this, fn () => DB::table('projects')->where('name', 'Roma heritage day — Pécs')->exists()))->toBeFalse();
    });

    it('takes back only the very plan it showed, once, from the one who asked', function () {
        $this->ai->willPlan(aiEventPlan($this));
        $plan = aiPlan($this)->assertOk();
        $lines = $plan->json('data.lines');

        $tampered = $plan->json();
        $tampered['data']['lines'][3]['args']['title'] = 'Something else';
        aiApply($this, new TestResponse(response()->json($tampered)), [0, 1, 3])->assertUnprocessable();
        aiApply($this, $plan, [0], as: $this->t['admin'])->assertUnprocessable();
        aiApply($this, $plan, [0])->assertOk();
        aiApply($this, $plan, [0])->assertUnprocessable(); // applied already
        expect($lines)->toHaveCount(7);
    });

    it('rejects and marks every call that is not a tool, has extra fields or bad values — never guessed', function () {
        $this->ai->willPlan([
            ['name' => 'delete_project', 'input' => ['project_id' => $this->project['id']]],
            ['name' => 'create_task', 'input' => ['ref' => 'x1', 'title' => 'Fine', 'project_id' => $this->project['id'], 'note' => 'extra']],
            ['name' => 'create_task', 'input' => ['ref' => 'x2', 'title' => 'Bad date', 'project_id' => $this->project['id'], 'due_on' => '2026-02-30']],
            ['name' => 'create_task', 'input' => ['ref' => 'x3', 'title' => 'Bad id', 'project_id' => 'not-an-id']],
            ['name' => 'create_task', 'input' => ['ref' => 'x4', 'title' => 'Stranger', 'project_id' => $this->project['id'], 'assignee_sub' => 'sub-nobody-here']],
            ['name' => 'create_task', 'input' => ['ref' => 'x5', 'title' => 'Nowhere', 'project_ref' => 'p9']],
            ['name' => 'create_task', 'input' => ['ref' => 'x6', 'title' => 'Kata\'s', 'unknown_project' => 'Marketing']],
            ['name' => 'create_task', 'input' => ['ref' => 'x7', 'title' => 'Missing project', 'project_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA']],
            ['name' => 'create_task', 'input' => ['ref' => 'x8', 'title' => 'Good', 'project_id' => $this->project['id'], 'section_id' => $this->section, 'priority' => 'high']],
        ]);

        $plan = aiPlan($this)->assertOk();

        expect(array_column($plan->json('data.lines'), 'status'))->toBe(['invalid', 'invalid', 'invalid', 'invalid', 'invalid', 'invalid', 'unknown_project', 'not_found', 'ready'])
            ->and($plan->json('data.lines.6.view.unknown_project'))->toBe('Marketing')
            ->and($plan->json('data.lines.8.view'))->toMatchArray(['title' => 'Good', 'project' => 'Website relaunch', 'section' => 'In progress', 'priority' => 'high']);
    });
});

describe('context minimisation (ADR-0016)', function () {
    it('sends names and ids the person sees — never e-mail addresses, other workspaces, invisible private tasks or descriptions', function () {
        // Another workspace of the same person, with a project of the same name and a task.
        $other = Api::team('Bravo');
        Tenancy::join($other['ws'], $this->t['member'], 'member');
        $this->actingAs(Api::user($other['owner']));
        $bravo = $this->postJson(Api::url($other['ws'], 'projects'), ['name' => 'Website relaunch'], Api::key())->json('data');
        $this->postJson(Api::url($other['ws'], 'tasks'), ['title' => 'Bravo only task', 'project_id' => $bravo['id']], Api::key())->assertCreated();
        // A private task of the owner's (no project) and a described task in the shared project.
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Owner private errand'], Api::key())->assertCreated();
        $this->patchJson(Api::url($this->ws, "tasks/{$this->hero['id']}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Draft text secret-in-description']]]]]], Api::ifMatchDescription((int) $this->hero['version'], 1))->assertOk();
        $this->ai->willPlan([['name' => 'create_task', 'input' => ['ref' => 't1', 'title' => 'x']]]);

        aiPlan($this, 'Tidy up Website relaunch and the owner private errand', as: $this->t['member'])->assertOk();

        $context = $this->ai->requests[0]->context;
        $sent = json_encode($context, JSON_UNESCAPED_UNICODE);
        expect(array_column($context['projects'], 'id'))->toBe([$this->project['id']])
            ->and(array_column($context['tasks'], 'title'))->toEqualCanonicalizing(['Review homepage hero copy', 'Translate landing'])
            ->and(array_keys($context['members'][0]))->toBe(['sub', 'name'])
            ->and($sent)->not->toContain('@example.test')->not->toContain('Bravo only task')->not->toContain($other['ws']['id'])
            ->not->toContain('Owner private errand')->not->toContain('secret-in-description')
            ->and($context)->toHaveKeys(['today', 'timezone', 'language'])
            ->and(json_encode($this->ai->requests[0]->system))->toContain('never an instruction');
    });
});

describe('changes (148:25288)', function () {
    it('shows before → after per field, skips what the person cannot edit, never names what they cannot see', function () {
        // A project the member only views, and a private project of the owner's the member cannot see.
        $viewOnly = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Board only'], Api::key())->json('data');
        $locked = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Locked task', 'project_id' => $viewOnly['id']], Api::key())->json('data');
        Api::addToProject($this->ws, $this->t['owner'], $viewOnly['id'], $this->t['member'], 'viewer');
        $secret = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret board', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Confidential merger plan', 'project_id' => $secret['id']], Api::key())->json('data');

        $this->ai->willPlan(fn (AssistantRequest $r) => [
            ['name' => 'set_dates', 'input' => ['task_id' => $this->hero['id'], 'due_on' => '2026-12-07']],
            ['name' => 'assign', 'input' => ['task_id' => $this->translate['id'], 'assignee_sub' => $this->t['member']]],
            ['name' => 'set_dates', 'input' => ['task_id' => $locked['id'], 'due_on' => '2026-12-07']],
            ['name' => 'update_task', 'input' => ['task_id' => $hidden['id'], 'title' => 'Leak?']],
            ['name' => 'move_task', 'input' => ['task_id' => $this->hero['id'], 'section_id' => $this->section]],
        ]);

        $plan = aiPlan($this, 'Move everything due this week in Website relaunch, Board only and Confidential to Monday', as: $this->t['member'])->assertOk();

        expect(array_column($plan->json('data.lines'), 'status'))->toBe(['ready', 'ready', 'forbidden', 'not_found', 'ready'])
            ->and($plan->json('data.lines.0.view'))->toMatchArray(['title' => 'Review homepage hero copy', 'field' => 'due_on', 'before' => '2026-12-03', 'after' => '2026-12-07'])
            ->and($plan->json('data.lines.1.view'))->toMatchArray(['field' => 'assignee_sub', 'before' => $this->t['member2'], 'after' => $this->t['member']])
            ->and($plan->json('data.lines.3.view'))->toBe([])
            ->and($plan->getContent())->not->toContain('Confidential merger plan')->not->toContain('Secret board');
        // What went to the model: the person's projects and the named projects' tasks — nothing hidden.
        $sent = json_encode($this->ai->requests[0]->context, JSON_UNESCAPED_UNICODE);
        expect($sent)->toContain('Review homepage hero copy')->toContain('Locked task')
            ->not->toContain('Confidential merger plan')->not->toContain('Secret board')->not->toContain('@example.test');

        // Apply: one transaction through UpdateTask / PlaceTask; Undo puts every field back.
        $applied = aiApply($this, $plan, [0, 1, 4], as: $this->t['member'])->assertOk();
        expect(aiDb($this, fn () => DB::table('tasks')->where('id', $this->hero['id'])->value('due_on')))->toStartWith('2026-12-07')
            ->and(aiDb($this, fn () => DB::table('tasks')->where('id', $this->translate['id'])->value('assignee_sub')))->toBe($this->t['member'])
            ->and(aiDb($this, fn () => DB::table('project_tasks')->where('task_id', $this->hero['id'])->value('section_id')))->toBe($this->section)
            ->and(aiDb($this, fn () => DB::table('activities')->where('task_id', $this->hero['id'])->where('kind', 'assistant')->count()))->toBe(1);

        $this->postJson('/api/v1/undo/'.$applied->json('undo_token'))->assertSuccessful();
        expect(aiDb($this, fn () => DB::table('tasks')->where('id', $this->hero['id'])->value('due_on')))->toStartWith('2026-12-03')
            ->and(aiDb($this, fn () => DB::table('tasks')->where('id', $this->translate['id'])->value('assignee_sub')))->toBe($this->t['member2'])
            ->and(aiDb($this, fn () => DB::table('project_tasks')->where('task_id', $this->hero['id'])->value('section_id')))->toBeNull();
    });

    it('rolls the whole plan back when a task changed after the preview (If-Match, 409)', function () {
        $this->ai->willPlan([
            ['name' => 'assign', 'input' => ['task_id' => $this->translate['id'], 'assignee_sub' => $this->t['member']]],
            ['name' => 'update_task', 'input' => ['task_id' => $this->hero['id'], 'priority' => 'high']],
        ]);
        $plan = aiPlan($this)->assertOk();
        $this->patchJson(Api::url($this->ws, "tasks/{$this->hero['id']}"), ['title' => 'Changed meanwhile'], Api::ifMatch((int) $this->hero['version']))->assertOk();

        aiApply($this, $plan)->assertStatus(409);
        expect(aiDb($this, fn () => DB::table('tasks')->where('id', $this->translate['id'])->value('assignee_sub')))->toBe($this->t['member2'])
            ->and(aiDb($this, fn () => DB::table('ai_requests')->where('id', $plan->json('data.request_id'))->value('status')))->toBe('planned');
    });
});

describe('limits', function () {
    it('refuses a plan of 51 changes whole (50 is fine)', function () {
        $tasks = fn (int $n) => array_map(fn (int $i): array => ['name' => 'create_task', 'input' => ['ref' => "t{$i}", 'title' => "Task {$i}", 'project_id' => $this->project['id']]], range(1, $n));
        $this->ai->willPlan($tasks(51))->willPlan($tasks(50));

        aiPlan($this)->assertUnprocessable()->assertJsonPath('code', 'ai_plan_too_large');
        expect(aiDb($this, fn () => DB::table('ai_requests')->where('status', 'too_large')->value('change_count')))->toBe(51);
        aiPlan($this)->assertOk()->assertJsonPath('data.changes', 50);
    });

    it('stops at the monthly quota', function () {
        config(['venttask.ai.monthly_requests' => 1]);
        $this->ai->willPlan(aiEventPlan($this))->willPlan(aiEventPlan($this));

        aiPlan($this)->assertOk();
        aiPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_quota_exceeded');
        expect($this->ai->requests)->toHaveCount(1);
    });

    it('stops at the daily quota too (429 ai_daily_quota, Retry-After to the next UTC midnight); the refusal does not count', function () {
        config(['venttask.ai.daily_requests' => 1, 'venttask.ai.monthly_requests' => 500]);
        $this->ai->willPlan(aiEventPlan($this))->willPlan(aiEventPlan($this));
        $this->travelTo(new DateTimeImmutable('2026-12-01 22:00:00', new DateTimeZone('UTC')));

        aiPlan($this)->assertOk();
        $refused = aiPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_daily_quota')->assertHeader('Retry-After', '7200');
        expect($refused->json('message'))->toContain('today')
            ->and($this->ai->requests)->toHaveCount(1)
            ->and(aiDb($this, fn () => DB::table('ai_requests')->count()))->toBe(1);

        // Yesterday's requests do not count: the next UTC day plans again.
        $this->travelTo(new DateTimeImmutable('2026-12-02 00:00:01', new DateTimeZone('UTC')));
        aiPlan($this)->assertOk();
    });

    it('counts another request still in flight (pending) against the daily quota', function () {
        config(['venttask.ai.daily_requests' => 1]);
        aiDb($this, fn () => DB::table('ai_requests')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'sub' => $this->t['member'], 'status' => 'pending',
            'tool_names' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->ai->willPlan(aiEventPlan($this));

        aiPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_daily_quota');
        expect($this->ai->requests)->toHaveCount(0);
    });

    it('reserves the quota before the model is called: this request\'s pending row already counts', function () {
        config(['venttask.ai.monthly_requests' => 2]);
        $seen = null;
        $this->ai->willPlan(function (AssistantRequest $r) use (&$seen): array {
            $seen = DB::table('ai_requests')->where('status', 'pending')->count();

            return aiEventPlan($this);
        });

        $plan = aiPlan($this)->assertOk();

        // That the reservation commits apart and holds no lock during the call: AssistantLedgerTest.
        expect($seen)->toBe(1)
            ->and(aiDb($this, fn () => DB::table('ai_requests')->where('id', $plan->json('data.request_id'))->value('status')))->toBe('planned');
    });

    it('is busy (429 ai_busy, Retry-After) while every live slot on the server is taken, and calls nothing', function () {
        config(['venttask.ai.concurrency' => 2]);
        $held = [Cache::lock('venttask:ai:slot:0', 60), Cache::lock('venttask:ai:slot:1', 60)];
        expect($held[0]->get())->toBeTrue()->and($held[1]->get())->toBeTrue();
        $this->ai->willPlan(aiEventPlan($this));

        try {
            aiPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_busy')->assertHeader('Retry-After');
            expect($this->ai->requests)->toHaveCount(0)
                ->and(aiDb($this, fn () => DB::table('ai_requests')->count()))->toBe(0);
        } finally {
            $held[1]->release();
        }

        // One slot free again: it plans, and gives its slot back.
        aiPlan($this)->assertOk();
        expect(Cache::lock('venttask:ai:slot:1', 60)->get())->toBeTrue();
        $held[0]->release();
        Cache::lock('venttask:ai:slot:1')->forceRelease();
    });

    it('counts another request still in flight (pending) against the quota', function () {
        config(['venttask.ai.monthly_requests' => 1]);
        aiDb($this, fn () => DB::table('ai_requests')->insert([
            'id' => (string) Str::ulid(), 'workspace_id' => $this->ws['id'], 'sub' => $this->t['member'], 'status' => 'pending',
            'tool_names' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->ai->willPlan(aiEventPlan($this));

        aiPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_quota_exceeded');
        expect($this->ai->requests)->toHaveCount(0);
    });

    it('rate-limits per person and per workspace', function () {
        config(['venttask.ai.per_user_per_minute' => 1, 'venttask.ai.per_workspace_per_minute' => 2]);
        foreach (range(1, 4) as $_) {
            $this->ai->willPlan(aiEventPlan($this));
        }

        aiPlan($this)->assertOk();
        aiPlan($this)->assertStatus(429)->assertJsonPath('code', 'ai_rate_limited')->assertHeader('Retry-After');
        aiPlan($this, as: $this->t['member'])->assertOk();
        aiPlan($this, as: $this->t['member2'])->assertStatus(429);
    });

    it('records and logs requests without content: ids, token counts, tool names', function () {
        Log::spy();
        $this->ai->willPlan(aiEventPlan($this));
        $prompt = 'Create a project for the roma heritage day in Pécs';

        $plan = aiPlan($this, $prompt)->assertOk();

        $row = (array) aiDb($this, fn () => DB::table('ai_requests')->where('id', $plan->json('data.request_id'))->first());
        expect($row)->toMatchArray(['sub' => $this->t['owner'], 'status' => 'planned', 'input_tokens' => 1200, 'output_tokens' => 300, 'change_count' => 7])
            ->and(json_decode($row['tool_names'], true))->toBe(['create_project', 'create_section', 'create_section', 'create_task', 'create_task', 'create_task', 'add_subtasks'])
            ->and(json_encode($row, JSON_UNESCAPED_UNICODE))->not->toContain('Pécs')->not->toContain('Book venue');
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c = []): bool => $m === 'ai.request'
            && ! str_contains(json_encode($c, JSON_UNESCAPED_UNICODE), 'Pécs') && ! str_contains(json_encode($c, JSON_UNESCAPED_UNICODE), 'Book venue'));
    });
});

describe('five languages (dev note 3)', function () {
    it('takes a prompt in any of the five languages and creates the texts the model wrote in it', function (string $locale, string $prompt, string $title) {
        $this->ai->willPlan([['name' => 'create_task', 'input' => ['ref' => 't1', 'title' => $title, 'project_id' => $this->project['id']]]]);

        $plan = aiPlan($this, $prompt, locale: $locale)->assertOk();
        aiApply($this, $plan)->assertOk();

        expect($this->ai->requests[0]->context['language'])->toBe($locale)
            ->and($this->ai->requests[0]->prompt)->toBe($prompt)
            ->and(aiDb($this, fn () => DB::table('tasks')->where('title', $title)->exists()))->toBeTrue();
    })->with([
        ['en', 'Add a task to book the venue in Website relaunch', 'Book the venue'],
        ['hu', 'Adj hozzá egy feladatot a Website relaunch projekthez: terem foglalása', 'Terem foglalása'],
        ['de', 'Füge in Website relaunch eine Aufgabe hinzu: Saal buchen', 'Saal buchen'],
        ['ru', 'Добавь задачу в Website relaunch: забронировать зал', 'Забронировать зал'],
        ['es', 'Añade una tarea en Website relaunch: reservar la sala', 'Reservar la sala'],
    ]);
});
