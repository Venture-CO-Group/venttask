<?php

declare(strict_types=1);

use App\Modules\Export\Application\Jobs\BuildProjectExport;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.10 part 4 — the M6.5 gaps (Figma 156:25994, dev notes 156:26360) and extras 3–5: the template
 * manager (rename, duplicate, edit content, delete with Undo; "used N×"; workspace templates only
 * for admins), a task saved as a template for this project or the workspace with include options
 * and a relative due date, "Duplicate project…" with a date shift, "Export…" (CSV / JSON with
 * options; a large one queued → an Inbox line with a personal, signed link that dies after 24 h).
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-01 09:00:00');
    $this->storage = new FakeFileStorage;
    app()->instance(FileStorage::class, $this->storage);
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'], Api::key())->assertCreated()->json('data');
    $this->section = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/sections"), ['name' => 'Design'], Api::key())->json('data.id');
    Api::addToProject($this->ws, $this->t['member'], $this->project['id'], $this->t['member2'], 'editor');
    $this->task = $this->postJson(Api::url($this->ws, 'tasks'), [
        'title' => 'Landing page section', 'project_id' => $this->project['id'], 'section_id' => $this->section,
        'start_on' => '2026-11-30', 'due_on' => '2026-12-04', 'assignee_sub' => $this->t['member2'],
    ], Api::key())->json('data');
    $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hero, features, pricing']]]]]], Api::ifMatchDescription(1, 1))->assertOk();
    $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Copy', 'parent_id' => $this->task['id']], Api::key())->assertCreated();
    $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Visuals', 'parent_id' => $this->task['id']], Api::key())->assertCreated();
    $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Use the new palette']]]]]], Api::key())->assertCreated();
});

afterEach(fn () => Carbon::setTestNow());

function opsSaveTask(object $test, array $body = []): array
{
    return $test->postJson(Api::url($test->ws, "tasks/{$test->task['id']}/templates"), ['name' => 'Landing section', 'scope' => 'project', 'project_id' => $test->project['id'], ...$body], Api::key())->assertCreated()->json('data');
}

function opsList(object $test, ?string $projectId = null): array
{
    return $test->getJson(Api::url($test->ws, 'project-templates?kind=task'.($projectId ? "&project={$projectId}" : '')))->assertOk()->json('data');
}

describe('task templates for this project — M6.10 (Figma 156:26272, 156:26299)', function () {
    it('saves with include options and a due date relative to today; applied, it lands +3 days with the assignee', function () {
        $template = opsSaveTask($this, ['include' => ['description' => true, 'subtasks' => true, 'values' => true, 'assignee' => true, 'due' => true]]);
        expect($template)->toMatchArray(['scope' => 'project', 'project_id' => $this->project['id'], 'subtasks' => 2, 'used' => 0, 'can_manage' => true]);

        $applied = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/apply-template"), ['template_id' => $template['id']], Api::key())->assertCreated()->json('data.task_id');
        $task = $this->getJson(Api::url($this->ws, "tasks/{$applied}"))->assertOk()->json('data');
        expect($task['due_on'])->toBe('2026-12-04')->and($task['assignee_sub'])->toBe($this->t['member2'])->and(json_encode($task['description']))->toContain('Hero');
        expect(collect(opsList($this, $this->project['id']))->firstWhere('id', $template['id'])['used'])->toBe(1);
    });

    it('leaves out what was switched off — and never assigns someone who cannot see the project', function () {
        $template = opsSaveTask($this, ['include' => ['description' => false, 'subtasks' => false, 'values' => false, 'assignee' => true, 'due' => false]]);
        expect($template['subtasks'])->toBe(0);
        $payload = Api::inScope($this->ws, $this->t['member'], fn () => json_decode((string) DB::table('project_templates')->where('id', $template['id'])->value('payload'), true));
        expect($payload['task'])->toMatchArray(['description' => null, 'due' => null, 'start' => null, 'subtasks' => [], 'assignee' => $this->t['member2']]);

        // A private project where member2 is not a member: the assignee is dropped, the task still comes.
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Private', 'visibility' => 'private'], Api::key())->json('data');
        $workspaceWide = opsSaveTask($this, ['scope' => 'personal', 'include' => ['assignee' => true]]);
        $applied = $this->postJson(Api::url($this->ws, "projects/{$private['id']}/apply-template"), ['template_id' => $workspaceWide['id']], Api::key())->assertCreated()->json('data.task_id');
        expect($this->getJson(Api::url($this->ws, "tasks/{$applied}"))->json('data.assignee_sub'))->toBeNull();
    });

    it('shows a project template only in its project, to those who see it; the workspace scope is for admins', function () {
        $template = opsSaveTask($this);
        expect(collect(opsList($this, $this->project['id']))->pluck('id'))->toContain($template['id']);
        $other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'], Api::key())->json('data');
        expect(collect(opsList($this, $other['id']))->pluck('id'))->not->toContain($template['id']);

        // member2 sees the project: sees the template (but manages only what is theirs or as project admin).
        $this->actingAs(Api::user($this->t['member2']));
        $row = collect(opsList($this, $this->project['id']))->firstWhere('id', $template['id']);
        expect($row)->not->toBeNull()->and($row['can_manage'])->toBeFalse();
        $this->patchJson(Api::url($this->ws, "project-templates/{$template['id']}"), ['name' => 'Mine now'])->assertForbidden();
    });

    it('keeps a private project\'s template from anyone who cannot see the project (404)', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Board only', 'visibility' => 'private'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Secret launch', 'project_id' => $private['id']], Api::key())->json('data');
        $template = $this->postJson(Api::url($this->ws, "tasks/{$hidden['id']}/templates"), ['name' => 'Secret', 'scope' => 'project', 'project_id' => $private['id']], Api::key())->assertCreated()->json('data');

        // member2 is a member of the workspace, not of the private project.
        $this->actingAs(Api::user($this->t['member2']));
        expect(collect(opsList($this, $private['id']))->pluck('id'))->not->toContain($template['id']);
        $this->patchJson(Api::url($this->ws, "project-templates/{$template['id']}"), ['name' => 'x'])->assertNotFound();
        $this->getJson(Api::url($this->ws, "project-templates/{$template['id']}/content"))->assertNotFound();
        $this->postJson(Api::url($this->ws, "project-templates/{$template['id']}/duplicate"), ['name' => 'x'], Api::key())->assertNotFound();
    });
});

describe('the template manager — M6.10 (Figma 156:26037)', function () {
    it('renames, duplicates and deletes with an Undo; deleting never touches tasks made from it', function () {
        $template = opsSaveTask($this);
        $this->patchJson(Api::url($this->ws, "project-templates/{$template['id']}"), ['name' => 'Landing section v2'])->assertOk()->assertJsonPath('data.name', 'Landing section v2');

        $copy = $this->postJson(Api::url($this->ws, "project-templates/{$template['id']}/duplicate"), ['name' => 'Landing section v2 (copy)'], Api::key())->assertCreated()->json('data');
        expect($copy)->toMatchArray(['name' => 'Landing section v2 (copy)', 'scope' => 'project', 'subtasks' => 2, 'used' => 0])->and($copy['id'])->not->toBe($template['id']);

        $made = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/apply-template"), ['template_id' => $template['id']], Api::key())->json('data.task_id');
        $token = $this->deleteJson(Api::url($this->ws, "project-templates/{$template['id']}"))->assertOk()->json('undo_token');
        expect(collect(opsList($this, $this->project['id']))->pluck('id'))->not->toContain($template['id']);
        $this->getJson(Api::url($this->ws, "tasks/{$made}"))->assertOk();
        $this->postJson('/api/v1/undo/'.$token)->assertOk();
        expect(collect(opsList($this, $this->project['id']))->pluck('id'))->toContain($template['id']);
    });

    it('lets members use a workspace template but not manage it; a member\'s duplicate of it is their own', function () {
        $this->actingAs(Api::user($this->t['admin']));
        $template = opsSaveTask($this, ['scope' => 'workspace']);
        $this->actingAs(Api::user($this->t['member']));
        $row = collect(opsList($this, $this->project['id']))->firstWhere('id', $template['id']);
        expect($row)->toMatchArray(['scope' => 'workspace', 'can_manage' => false]);
        $this->patchJson(Api::url($this->ws, "project-templates/{$template['id']}"), ['name' => 'x'])->assertForbidden();
        $this->deleteJson(Api::url($this->ws, "project-templates/{$template['id']}"))->assertForbidden();
        $this->putJson(Api::url($this->ws, "project-templates/{$template['id']}/content"), ['title' => 'x', 'subtasks' => []])->assertForbidden();
        $copy = $this->postJson(Api::url($this->ws, "project-templates/{$template['id']}/duplicate"), ['name' => 'Mine'], Api::key())->assertCreated()->json('data');
        expect($copy)->toMatchArray(['scope' => 'personal', 'can_manage' => true]);
        // A member never shares with the workspace.
        opsSaveTask($this, ['scope' => 'project']);
        $this->postJson(Api::url($this->ws, "tasks/{$this->task['id']}/templates"), ['name' => 'x', 'scope' => 'workspace'], Api::key())->assertForbidden();
    });

    it('edits a task template\'s content: title, description, subtasks and the relative due day', function () {
        $template = opsSaveTask($this, ['include' => ['due' => true]]);
        $content = $this->getJson(Api::url($this->ws, "project-templates/{$template['id']}/content"))->assertOk()->json('data');
        expect($content)->toMatchArray(['title' => 'Landing page section', 'due' => 3])->and(collect($content['subtasks'])->pluck('title')->all())->toBe(['Copy', 'Visuals']);

        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'New brief']]]]];
        $saved = $this->putJson(Api::url($this->ws, "project-templates/{$template['id']}/content"), ['title' => 'Landing (v3)', 'description' => $doc, 'subtasks' => [['title' => 'Visuals'], ['title' => 'QA']], 'due' => 5])
            ->assertOk()->json('data');
        expect($saved)->toMatchArray(['title' => 'Landing (v3)', 'subtasks' => 2]);
        $again = $this->getJson(Api::url($this->ws, "project-templates/{$template['id']}/content"))->json('data');
        expect($again['due'])->toBe(5)->and(collect($again['subtasks'])->pluck('title')->all())->toBe(['Visuals', 'QA']);
        // Raw HTML never goes in: the description is the allowlisted Tiptap JSON.
        $this->putJson(Api::url($this->ws, "project-templates/{$template['id']}/content"), ['title' => 'x', 'description' => ['type' => 'doc', 'content' => [['type' => 'html', 'text' => '<script>']]], 'subtasks' => []])->assertUnprocessable();
    });
});

it('lists templates with their field counts without loading every payload (closing review R7)', function () {
    $made = opsSaveTask($this, ['include' => ['description' => true, 'subtasks' => true, 'values' => true, 'assignee' => true, 'due' => true]]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $listed = collect(opsList($this, $this->project['id']))->firstWhere('id', $made['id']);
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $q) => str_contains($q, 'project_templates'))->implode("\n");
    DB::disableQueryLog();
    expect($listed)->toMatchArray(['fields' => $made['fields'], 'title' => $made['title'], 'type' => $made['type'], 'subtasks' => 2])
        ->and($queries)->toContain('project_templates')->not->toContain('"payload",')->not->toContain('"payload" from');
});

it('takes a project\'s own templates along when the project is deleted for good (closing review R8)', function () {
    $made = opsSaveTask($this);
    $this->deleteJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertOk();
    $count = fn () => Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_templates')->where('id', $made['id'])->count());
    expect($count())->toBe(1); // in the trash the project can still come back
    $this->deleteJson(Api::url($this->ws, "trash/projects/{$this->project['id']}"))->assertOk();
    expect($count())->toBe(0);
});

describe('Duplicate project… — M6.10 extra 3 (Figma 156:26171)', function () {
    it('copies what was chosen, shifts the dates to the chosen start, and undoes', function () {
        $res = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), [
            'name' => 'Website relaunch (copy)', 'start_on' => '2027-01-04',
            'include' => ['tasks' => true, 'subtasks' => true, 'fields' => true, 'assignees' => true, 'dates' => true, 'comments' => true],
        ], Api::key())->assertCreated();
        $copy = $res->json('data');
        expect($copy['name'])->toBe('Website relaunch (copy)')->and($copy['id'])->not->toBe($this->project['id']);
        $board = $this->getJson(Api::url($this->ws, "projects/{$copy['id']}/tasks"))->assertOk()->json('data');
        $top = collect($board)->firstWhere('title', 'Landing page section');
        // Day 0 was 30 Nov (its start): 4 Jan 2027 is the new day 0, the due day follows (+4).
        expect($top['start_on'])->toBe('2027-01-04')->and($top['due_on'])->toBe('2027-01-08')->and($top['assignee_sub'])->toBe($this->t['member2']);
        $timeline = $this->getJson(Api::url($this->ws, "tasks/{$top['id']}/timeline"))->assertOk()->getContent();
        expect($timeline)->toContain('Use the new palette')->toContain('duplicate');

        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertOk();
        $this->getJson(Api::url($this->ws, "projects/{$copy['id']}"))->assertNotFound();
    });

    it('without tasks keeps the sections; without dates and people, none', function () {
        $copy = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'Bare', 'include' => ['tasks' => true, 'subtasks' => false, 'fields' => false, 'assignees' => false, 'dates' => false, 'comments' => false]], Api::key())->assertCreated()->json('data');
        $top = collect($this->getJson(Api::url($this->ws, "projects/{$copy['id']}/tasks"))->json('data'))->firstWhere('title', 'Landing page section');
        expect($top['due_on'])->toBeNull()->and($top['assignee_sub'])->toBeNull();
        $empty = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'Sections only', 'include' => ['tasks' => false]], Api::key())->assertCreated()->json('data');
        $board = $this->getJson(Api::url($this->ws, "projects/{$empty['id']}/tasks"))->json();
        expect($board['data'])->toBe([])->and(collect($board['sections'])->pluck('name')->all())->toContain('Design');
    });

    it('answers 404 for a project one cannot see and 403 for a guest', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Private', 'visibility' => 'private'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "projects/{$private['id']}/duplicate"), ['name' => 'x'], Api::key())->assertNotFound();
        $beta = Api::team('Beta');
        $this->actingAs(Api::user($beta['owner']));
        $this->postJson(Api::url($beta['ws'], "projects/{$this->project['id']}/duplicate"), ['name' => 'x'], Api::key())->assertNotFound();
    });
});

describe('Duplicate project… — closing review, security #3 (rule 2)', function () {
    it('takes an editor or more on the source: a commenter and a viewer get 403', function () {
        foreach (['commenter', 'viewer'] as $role) {
            Api::inScope($this->ws, $this->t['member'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->update(['role' => $role]));
            $this->actingAs(Api::user($this->t['member2']));
            $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'x'], Api::key())->assertForbidden();
        }
        Api::inScope($this->ws, $this->t['member'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->update(['role' => 'editor']));
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'x'], Api::key())->assertCreated();
    });

    it('copies a private project\'s comments only for its admins, and its copy stays private (422 on visibility=workspace)', function () {
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch($this->project['version']))->assertOk();
        // An editor of the private project: the copy, but not its comments.
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'x', 'include' => ['comments' => true]], Api::key())
            ->assertForbidden()->assertJsonPath('code', 'duplicate_comments_private');
        $copy = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'Editor copy'], Api::key())->assertCreated()->json('data');
        expect($copy['visibility'])->toBe('private');
        $this->patchJson(Api::url($this->ws, "projects/{$copy['id']}"), ['visibility' => 'workspace'], Api::ifMatch($copy['version']))
            ->assertUnprocessable()->assertJsonPath('code', 'project_copy_private');
        $this->patchJson(Api::url($this->ws, "projects/{$copy['id']}"), ['name' => 'Renamed copy'], Api::ifMatch($copy['version']))->assertOk();

        // Its admin copies the comments too.
        $this->actingAs(Api::user($this->t['member']));
        $full = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'Admin copy', 'include' => ['comments' => true]], Api::key())->assertCreated()->json('data');
        $top = collect($this->getJson(Api::url($this->ws, "projects/{$full['id']}/tasks"))->json('data'))->firstWhere('title', 'Landing page section');
        expect($this->getJson(Api::url($this->ws, "tasks/{$top['id']}/timeline"))->getContent())->toContain('Use the new palette');

        // A copy of a public project may go either way.
        $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'workspace'], Api::ifMatch($this->project['version'] + 1))->assertOk();
        $open = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/duplicate"), ['name' => 'Open copy'], Api::key())->assertCreated()->json('data');
        $this->patchJson(Api::url($this->ws, "projects/{$open['id']}"), ['visibility' => 'private'], Api::ifMatch($open['version']))->assertOk();
        $this->patchJson(Api::url($this->ws, "projects/{$open['id']}"), ['visibility' => 'workspace'], Api::ifMatch($open['version'] + 1))->assertOk();
    });
});

describe('Export… — M6.10 extra 4 (Figma 156:26226)', function () {
    it('downloads a small project at once as CSV or JSON, with the options', function () {
        $this->patchJson(Api::url($this->ws, "tasks/{$this->task['id']}"), ['completed' => true], Api::ifMatch(2))->assertOk();
        $all = $this->get(Api::url($this->ws, "projects/{$this->project['id']}/export?format=csv&completed=1&subtasks=1"))->assertOk()->getContent();
        expect($all)->toContain('Landing page section')->toContain('Visuals');
        $open = $this->get(Api::url($this->ws, "projects/{$this->project['id']}/export?format=csv&completed=0&subtasks=1"))->assertOk()->getContent();
        expect($open)->not->toContain('Landing page section');
        $top = $this->get(Api::url($this->ws, "projects/{$this->project['id']}/export?format=csv&completed=1&subtasks=0"))->assertOk()->getContent();
        expect($top)->toContain('Landing page section')->not->toContain('Visuals');
        $withComments = $this->get(Api::url($this->ws, "projects/{$this->project['id']}/export?format=csv&comments=1"))->assertOk()->getContent();
        expect($withComments)->toContain('Use the new palette');
        $json = $this->get(Api::url($this->ws, "projects/{$this->project['id']}/export?format=json&comments=0"))->assertOk()->getContent();
        expect($json)->not->toContain('Use the new palette');
        // Small: the request says "download now".
        $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/exports"), ['format' => 'csv', 'completed' => true, 'subtasks' => true, 'comments' => false], Api::key())
            ->assertOk()->assertJsonPath('data.mode', 'direct');
    });

    it('queues a large one; the Inbox line carries a personal signed link that downloads for 24 h only', function () {
        config()->set('venttask.exports.direct_max_tasks', 1);
        $queued = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/exports"), ['format' => 'json', 'completed' => true, 'subtasks' => true, 'comments' => true], Api::key())->assertStatus(202);
        expect($queued->json('data.mode'))->toBe('queued');
        app(DrainOutbox::class)->handle(500);

        $line = collect($this->getJson('/api/v1/me/inbox')->json('items'))->firstWhere('kind', 'project_export_ready');
        expect($line)->not->toBeNull()->and($line['project']['name'] ?? null)->toBe('Website relaunch');
        $link = (string) $line['link'];
        expect($link)->toContain('signature=')->toContain('expires=');
        $path = parse_url($link, PHP_URL_PATH).'?'.parse_url($link, PHP_URL_QUERY);

        // The requester: a redirect to a short-lived attachment download.
        $download = $this->get($path)->assertRedirect();
        expect($download->headers->get('Location'))->toContain('attachment');

        // Tampered, or someone else — even an owner of the workspace: 404.
        $this->get(str_replace('signature=', 'signature=0', $path))->assertNotFound();
        $this->actingAs(Api::user($this->t['owner']));
        $this->get($path)->assertNotFound();
        // Another workspace knows nothing of it.
        $beta = Api::team('Beta');
        $this->actingAs(Api::user($beta['owner']));
        $this->get(str_replace($this->ws['slug'], $beta['ws']['slug'], $path))->assertNotFound();

        // After 24 h the link is dead.
        $this->actingAs(Api::user($this->t['member']));
        $this->travel(25)->hours();
        $this->get($path)->assertNotFound();
    });

    it('keeps one queued or running build per person and project, and a few an hour (closing review S4)', function () {
        Bus::fake([BuildProjectExport::class]);
        config()->set('venttask.exports.direct_max_tasks', 1);
        config()->set('venttask.exports.queued_per_hour', 2);
        $this->actingAs(Api::user($this->t['member2'])); // an editor — any reader may export
        $ask = fn () => $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/exports"), ['format' => 'csv'], Api::key());
        $first = $ask()->assertStatus(202)->json('data.id');
        expect($ask()->assertStatus(202)->json('data.id'))->toBe($first);
        $runs = fn (Closure $do) => Api::inScope($this->ws, $this->t['owner'], fn () => $do(DB::table('export_runs')->where('created_by', $this->t['member2'])->whereNotNull('project_id')));
        expect($runs(fn ($q) => $q->count()))->toBe(1);
        Bus::assertDispatchedTimes(BuildProjectExport::class, 1);

        // Once it is done, another may be built — within the hourly limit.
        $runs(fn ($q) => $q->update(['status' => 'running']));
        expect($ask()->assertStatus(202)->json('data.id'))->toBe($first);
        $runs(fn ($q) => $q->update(['status' => 'done']));
        $second = $ask()->assertStatus(202)->json('data.id');
        expect($second)->not->toBe($first);
        $runs(fn ($q) => $q->update(['status' => 'failed']));
        $ask()->assertStatus(429)->assertJsonPath('code', 'export_rate_limited')->assertHeader('Retry-After');
        $this->travel(61)->minutes();
        $ask()->assertStatus(202);
    });

    it('does not answer with a run its dead worker left behind; the job\'s failure marks the run failed (closing re-review)', function () {
        Bus::fake([BuildProjectExport::class]);
        config()->set('venttask.exports.direct_max_tasks', 1);
        $ask = fn () => $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/exports"), ['format' => 'csv'], Api::key());
        $first = $ask()->assertStatus(202)->json('data.id');
        $run = fn (string $id, Closure $do) => Api::inScope($this->ws, $this->t['owner'], fn () => $do(DB::table('export_runs')->where('id', $id)));
        $run($first, fn ($q) => $q->update(['status' => 'running']));
        // Within the job's timeout (+ margin) it is still live; past it, it is dead — a new build starts.
        $this->travel(15)->minutes();
        expect($ask()->assertStatus(202)->json('data.id'))->toBe($first);
        $this->travel(3)->minutes();
        $second = $ask()->assertStatus(202)->json('data.id');
        expect($second)->not->toBe($first);
        Bus::assertDispatchedTimes(BuildProjectExport::class, 2);

        // A worker that dies or times out: the queue calls failed() — the run is failed, the requester told.
        (new BuildProjectExport($this->ws['id'], $second))->failed(new RuntimeException('timed out'));
        expect($run($second, fn ($q) => $q->value('status')))->toBe('failed');
        app(DrainOutbox::class)->handle(500);
        expect(collect($this->getJson('/api/v1/me/inbox')->json('items'))->pluck('kind')->all())->toContain('project_export_failed');
    });

    it('answers 404 for a project one cannot see', function () {
        $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Private', 'visibility' => 'private'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member2']));
        $this->postJson(Api::url($this->ws, "projects/{$private['id']}/exports"), ['format' => 'csv'], Api::key())->assertNotFound();
        $this->get("/w/{$this->ws['slug']}/p/{$private['id']}/print")->assertNotFound();
    });

    it('lays the project out for printing, with the options', function () {
        $this->get("/w/{$this->ws['slug']}/p/{$this->project['id']}/print?comments=1&subtasks=0")->assertOk()
            ->assertInertia(fn ($page) => $page->component('Project/Print')->where('project.name', 'Website relaunch')
                ->where('tasks', fn ($tasks) => collect($tasks)->pluck('title')->all() === ['Landing page section'] && collect($tasks)->first()['comments'][0]['text'] === 'Use the new palette'));
    });
});
