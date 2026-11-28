<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
});

function createProject(object $test, string $as, array $body = []): array
{
    return $test->actingAs(Api::user($test->t[$as]))
        ->postJson(Api::url($test->ws, 'projects'), ['name' => 'Launch', ...$body], Api::key())
        ->assertCreated()
        ->json('data');
}

describe('projects — M1.1', function () {
    it('lets owner, admin and member create a project, as its admin; never a guest', function () {
        foreach (['owner', 'admin', 'member'] as $role) {
            $project = createProject($this, $role);
            expect($project['role'])->toBe('admin')->and($project['visibility'])->toBe('workspace');
        }

        $this->actingAs(Api::user($this->t['guest']))
            ->postJson(Api::url($this->ws, 'projects'), ['name' => 'Nope'], Api::key())
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden');
    });

    it('validates name, visibility, view and template', function () {
        $this->actingAs(Api::user($this->t['member']))
            ->postJson(Api::url($this->ws, 'projects'), ['name' => '', 'visibility' => 'public', 'default_view' => 'gantt', 'template' => 'x'], Api::key())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'visibility', 'default_view', 'template'])
            ->assertJsonPath('code', 'validation_failed');
    });

    it('builds a template in the creator language: sections, done column and sample tasks', function () {
        Tenancy::profile($hu = Tenancy::sub(), 'hu');
        Tenancy::join($this->ws, $hu, 'member');

        $project = createProject($this, 'member', ['template' => 'kanban']);
        $this->actingAs(Api::user($hu));
        $board = $this->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->assertOk()->json();

        expect(collect($board['sections'])->pluck('name')->all())->toBe(['To do', 'In progress', 'Done'])
            ->and(collect($board['sections'])->pluck('is_done_column')->all())->toBe([false, false, true])
            ->and(collect($board['data'])->pluck('title')->all())->toBe(['Drag me to In progress', 'Add your first real task']);
    });

    it('writes the template in Hungarian for a Hungarian creator', function () {
        Tenancy::profile($hu = Tenancy::sub(), 'hu');
        Tenancy::join($this->ws, $hu, 'member');

        $project = $this->actingAs(Api::user($hu))
            ->postJson(Api::url($this->ws, 'projects'), ['name' => 'Pályázat 2027', 'template' => 'grant'], Api::key())
            ->assertCreated()->json('data');
        $board = $this->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json();

        expect(collect($board['sections'])->pluck('name')->all())->toBe(['Előkészítés', 'Beadás', 'Megvalósítás', 'Elszámolás'])
            ->and($board['data'][0]['title'])->toBe('Nézd át a jogosultsági feltételeket');
    });

    it('lists the five templates with names in the user language', function () {
        $de = Tenancy::sub();
        Tenancy::profile($de, 'de');
        Tenancy::join($this->ws, $de, 'member');

        $this->actingAs(Api::user($de))
            ->getJson(Api::url($this->ws, 'templates'))
            ->assertOk()
            ->assertJsonPath('data.*.key', ['blank', 'kanban', 'weekly', 'client', 'grant'])
            ->assertJsonPath('data.2.name', 'Wochenplan')
            ->assertJsonPath('data.3.sections', ['Eingang', 'Planung', 'Produktion', 'Freigabe', 'Erledigt']);
    });

    it('hides a private project from members who were not added (404), not from admins', function () {
        $private = createProject($this, 'member', ['visibility' => 'private', 'name' => 'Secret']);

        $this->actingAs(Api::user($this->t['member2']))->getJson(Api::url($this->ws, "projects/{$private['id']}"))->assertNotFound();
        expect($this->getJson(Api::url($this->ws, 'projects'))->json('data.*.name'))->not->toContain('Secret');

        foreach (['owner', 'admin'] as $role) {
            $this->actingAs(Api::user($this->t[$role]))->getJson(Api::url($this->ws, "projects/{$private['id']}"))
                ->assertOk()->assertJsonPath('data.role', 'admin');
        }
    });

    it('shows a guest only the projects they were added to', function () {
        $open = createProject($this, 'member', ['name' => 'Open']);
        $shared = createProject($this, 'member', ['name' => 'Shared']);
        Api::addToProject($this->ws, $this->t['owner'], $shared['id'], $this->t['guest'], 'commenter');

        $this->actingAs(Api::user($this->t['guest']));
        expect($this->getJson(Api::url($this->ws, 'projects'))->json('data.*.name'))->toBe(['Shared']);
        $this->getJson(Api::url($this->ws, "projects/{$open['id']}"))->assertNotFound();
        $this->getJson(Api::url($this->ws, "projects/{$shared['id']}"))->assertOk()->assertJsonPath('data.role', 'commenter');
    });

    it('lets a member see a workspace project as its default role (editor)', function () {
        $project = createProject($this, 'member');

        $this->actingAs(Api::user($this->t['member2']))
            ->getJson(Api::url($this->ws, "projects/{$project['id']}"))
            ->assertOk()->assertJsonPath('data.role', 'editor');
    });

    it('updates with If-Match; a stale version gets 409 with the current project', function () {
        $project = createProject($this, 'member');
        $url = Api::url($this->ws, "projects/{$project['id']}");

        $this->patchJson($url, ['name' => 'No version'])->assertStatus(428)->assertJsonPath('code', 'if_match_required');
        $this->patchJson($url, ['name' => 'Renamed'], Api::ifMatch(1))->assertOk()
            ->assertJsonPath('data.name', 'Renamed')->assertJsonPath('data.version', 2)
            ->assertHeader('ETag', '"2"');
        $this->patchJson($url, ['name' => 'Lost update'], Api::ifMatch(1))
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('current.name', 'Renamed')
            ->assertJsonPath('current.version', 2);
    });

    it('lets only a project admin change settings', function () {
        $project = createProject($this, 'member');

        $this->actingAs(Api::user($this->t['member2']))
            ->patchJson(Api::url($this->ws, "projects/{$project['id']}"), ['name' => 'Mine now'], Api::ifMatch(1))
            ->assertForbidden();
    });

    it('archives a project: read-only, still visible', function () {
        $project = createProject($this, 'member');

        $this->patchJson(Api::url($this->ws, "projects/{$project['id']}"), ['archived' => true], Api::ifMatch(1))
            ->assertOk()->assertJsonPath('data.archived', true)->assertJsonPath('data.role', 'viewer');
        $this->getJson(Api::url($this->ws, "projects/{$project['id']}"))->assertOk();
    });

    it('moves a deleted project to the trash, with an undo token and a restore', function () {
        $project = createProject($this, 'member');
        $url = Api::url($this->ws, "projects/{$project['id']}");

        $undo = $this->deleteJson($url)->assertOk()->json('undo_token');
        expect($undo)->toBeString();
        $this->getJson($url)->assertNotFound();
        expect($this->getJson(Api::url($this->ws, 'trash'))->json('projects.*.id'))->toBe([$project['id']]);

        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        $this->getJson($url)->assertOk();

        $this->deleteJson($url)->assertOk();
        $this->postJson("{$url}/restore", [], Api::key())->assertOk();
        $this->getJson($url)->assertOk();
    });

    it('audits project writes', function () {
        $project = createProject($this, 'member');

        $actions = Api::inScope($this->ws, $this->t['member'], fn () => DB::table('audit_logs')->where('subject_id', $project['id'])->pluck('action')->all());
        expect($actions)->toContain('project.created');
    });
});

describe('sections — M1.1', function () {
    it('adds, renames, reorders and marks a done column; project admins only', function () {
        $project = createProject($this, 'member');
        $url = Api::url($this->ws, "projects/{$project['id']}/sections");

        $a = $this->postJson($url, ['name' => 'Backlog'], Api::key())->assertCreated()->json('data');
        $b = $this->postJson($url, ['name' => 'Done', 'is_done_column' => true], Api::key())->assertCreated()->json('data');
        $c = $this->postJson($url, ['name' => 'First', 'before_id' => $a['id']], Api::key())->assertCreated()->json('data');

        $this->patchJson(Api::url($this->ws, "sections/{$a['id']}"), ['name' => 'Ideas', 'after_id' => $b['id']])->assertOk();

        $board = $this->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json('sections');
        expect(collect($board)->pluck('name')->all())->toBe(['First', 'Done', 'Ideas'])
            ->and($board[1]['is_done_column'])->toBeTrue();

        $this->actingAs(Api::user($this->t['member2']))
            ->postJson($url, ['name' => 'Not mine'], Api::key())->assertForbidden();
    });

    it('refuses to delete a section with tasks (trashed ones too); deleting an empty one has an Undo', function () {
        $project = createProject($this, 'member', ['template' => 'kanban']);
        $sections = $this->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json('sections');

        $this->deleteJson(Api::url($this->ws, "sections/{$sections[0]['id']}"))->assertStatus(422)->assertJsonPath('code', 'section_not_empty');
        $undo = $this->deleteJson(Api::url($this->ws, "sections/{$sections[1]['id']}"))->assertOk()->json('undo_token');
        expect(collect($this->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json('sections'))->pluck('name')->all())->toBe(['To do', 'Done']);

        // Undo: the same section, in the same place, with its done flag.
        $this->postJson("/api/v1/undo/{$undo}")->assertOk();
        expect($this->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json('sections'))->toEqual($sections);
    });
});

it('lists the workspace\'s projects on their own page — the phone\'s Projects tab (Figma 122:11519)', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['member']));
    $this->get("/w/{$t['ws']['slug']}/projects")
        ->assertOk()
        ->assertInertia(fn ($p) => $p->component('Project/Index')->where('workspace.slug', $t['ws']['slug'])->has('shell.projects'));
});
