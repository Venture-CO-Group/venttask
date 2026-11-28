<?php

declare(strict_types=1);

use App\Modules\Platform\Application\Actions\DrainOutbox;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M3.3 (spec 5.2, Figma 115:5565–6271, 116:5388): project settings — general, members, sections,
 * archive. Only project admins; an archived project is read-only for everyone until restored.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['member2']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->assertCreated()->json('data');
});

it('opens only for project admins', function () {
    $this->get("/w/{$this->ws['slug']}/p/{$this->project['id']}/settings")->assertOk()->assertInertia(fn ($p) => $p->component('Project/Settings'));
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    $this->actingAs(Api::user($this->t['member']));
    $this->get("/w/{$this->ws['slug']}/p/{$this->project['id']}/settings")->assertForbidden();
    $this->actingAs(Api::user($this->t['guest']));
    $this->get("/w/{$this->ws['slug']}/p/{$this->project['id']}/settings")->assertNotFound();
});

it('saves a description with the rest of the general settings', function () {
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['description' => 'Launch on Dec 19', 'member_default_role' => 'commenter'], Api::ifMatch($this->project['version']))
        ->assertOk()->assertJsonPath('data.description', 'Launch on Dec 19')->assertJsonPath('data.member_default_role', 'commenter');
});

it('adds, changes and removes project members (undoable); owners and admins are locked admins', function () {
    $url = Api::url($this->ws, "projects/{$this->project['id']}/members");
    $this->putJson("{$url}/{$this->t['member']}", ['role' => 'commenter'])->assertOk();
    $this->putJson("{$url}/{$this->t['admin']}", ['role' => 'viewer'])->assertForbidden();
    $this->putJson("{$url}/sub-stranger", ['role' => 'viewer'])->assertUnprocessable();
    $list = collect($this->getJson($url)->assertOk()->json('data'))->keyBy('sub');
    expect($list[$this->t['member']])->toMatchArray(['role' => 'commenter', 'locked' => false, 'workspace_role' => 'member'])
        ->and($list[$this->t['owner']])->toMatchArray(['role' => 'admin', 'locked' => true]);

    $this->putJson("{$url}/{$this->t['member']}", ['role' => 'editor'])->assertOk();
    $undo = $this->deleteJson("{$url}/{$this->t['member']}")->assertOk()->json('undo_token');
    app(DrainOutbox::class)->handle(500);
    $this->actingAs(Api::user($this->t['member']));
    $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}"))->assertNotFound();
    $this->actingAs(Api::user($this->t['member2']));
    $this->postJson("/api/v1/undo/{$undo}")->assertOk();
    expect(Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member'])->value('role')))->toBe('editor');

    $this->actingAs(Api::user($this->t['member']));
    $this->getJson($url)->assertForbidden(); // editors do not manage members
});

it('turns a section into the done column and gives it a WIP limit', function () {
    $section = $this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/tasks"))->json('sections.0');
    $this->patchJson(Api::url($this->ws, "sections/{$section['id']}"), ['is_done_column' => true, 'wip_limit' => 3])->assertOk()
        ->assertJsonPath('data.is_done_column', true)->assertJsonPath('data.wip_limit', 3);
});

it('makes an archived project read-only until an admin restores it', function () {
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'editor');
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['archived' => true], Api::ifMatch($this->project['version']))->assertOk();
    $this->actingAs(Api::user($this->t['member']));
    $this->postJson(Api::url($this->ws, 'tasks'), ['title' => 'Late', 'project_id' => $this->project['id']], Api::key())->assertForbidden();
    $this->actingAs(Api::user($this->t['member2']));
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['archived' => false], Api::ifMatch($this->project['version'] + 1))->assertOk()->assertJsonPath('data.archived', false);
});

it('opens the calendar view; without it in the plan the page falls back to the list and says so', function () {
    $url = "/w/{$this->ws['slug']}/p/{$this->project['id']}/calendar";
    $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->component('Project/Show')->where('view', 'calendar')->where('calendarEnabled', true));
    config(['venttask.default_entitlements' => [...config('venttask.default_entitlements'), 'views.calendar' => false]]);
    $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->where('view', 'list')->where('calendarEnabled', false));
    $this->actingAs(Api::user($this->t['member']));
    $this->get($url)->assertNotFound(); // a private project of someone else
});

it('shows a project admin who is a plain member only their own e-mail address (M5.6 security S10, H27)', function () {
    $rows = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/members"))->assertOk()->json('data'))->keyBy('sub');

    expect($rows[$this->t['member2']]['email'])->not->toBeNull() // their own
        ->and($rows[$this->t['owner']]['email'])->toBeNull()
        ->and($rows[$this->t['admin']]['email'])->toBeNull();

    $this->actingAs(Api::user($this->t['owner']));
    $rows = collect($this->getJson(Api::url($this->ws, "projects/{$this->project['id']}/members"))->assertOk()->json('data'))->keyBy('sub');
    expect($rows[$this->t['member2']]['email'])->not->toBeNull();
});
