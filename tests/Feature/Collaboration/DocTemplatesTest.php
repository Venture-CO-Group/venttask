<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M7.2 (b), Figma 167:26654 dev notes 1–2 (+ 157:26454): doc templates. "From template" on the empty
 * doc and the page tree lists the built-in ones (Meeting notes, Project brief, Retro, Spec — in the
 * reader's language), the workspace's and this project's; using one makes a new page at v1 with its
 * title and body. "Save as template" (page tree ···): name 1–60; "This project" for the project
 * admin, "Whole workspace" for workspace owners and admins only (and never from a private project);
 * images and attachments are never saved (the template carries no file), mentions stay words.
 * Rename and Delete (Undo) as any template. Invisible doc, project or template: 404 (rule 2).
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->project = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Website relaunch'], Api::key())->assertCreated()->json('data');
    $this->other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'], Api::key())->assertCreated()->json('data');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member'], 'admin');
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['member2'], 'editor');
    $this->doc = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Client kickoff'], Api::key())->assertCreated()->json('data');
    $this->file = '01JBBBBBBBBBBBBBBBBBBBBBBB';
    $this->patchJson(Api::url($this->ws, "docs/{$this->doc['id']}"), ['body' => ['type' => 'doc', 'content' => [
        ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Agenda']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello '], ['type' => 'mention', 'attrs' => ['id' => $this->t['member'], 'label' => 'Mia']]]],
        ['type' => 'image', 'attrs' => ['file' => $this->file, 'alt' => 'Hero']],
        ['type' => 'fileAttachment', 'attrs' => ['file' => $this->file]],
    ]]], Api::ifMatch(1))->assertOk();
});

function dtList(object $test, ?string $project = null): array
{
    return $test->getJson(Api::url($test->ws, 'project-templates?kind=doc'.($project ? "&project={$project}" : '')))->assertOk()->json();
}

it('lists the four built-in doc templates with their title and body in the reader\'s language', function () {
    $list = dtList($this, $this->project['id']);
    expect(array_column($list['starters'], 'id'))->toBe(['starter:meeting_notes', 'starter:project_brief', 'starter:retro', 'starter:spec'])
        ->and($list['starters'][0])->toMatchArray(['kind' => 'doc', 'scope' => 'starter', 'name' => 'Meeting notes', 'title' => 'Meeting notes'])
        ->and($list['starters'][0]['body']['type'])->toBe('doc')
        ->and(json_encode($list['starters'][0]['body']))->toContain('Agenda')
        ->and($list['data'])->toBe([]);
});

it('makes a new page at v1 from a built-in template', function () {
    $page = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Retro', 'template' => 'starter:retro'], Api::key())->assertCreated()->json('data');
    expect($page)->toMatchArray(['title' => 'Retro', 'version' => 1])
        ->and(collect($page['body']['content'])->pluck('type')->all())->toContain('heading');
    expect($this->getJson(Api::url($this->ws, "docs/{$page['id']}/versions"))->json('data'))->toHaveCount(1);
});

it('saves a page for this project as its admin — without images, attachments or mentions — and uses it', function () {
    $this->actingAs(Api::user($this->t['member']));
    $saved = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Client kickoff', 'scope' => 'project'], Api::key())->assertCreated()->json('data');
    expect($saved)->toMatchArray(['kind' => 'doc', 'scope' => 'project', 'name' => 'Client kickoff', 'project_id' => $this->project['id'], 'can_manage' => true]);

    $stored = Api::inScope($this->ws, $this->t['owner'], fn () => json_decode((string) DB::table('project_templates')->where('id', $saved['id'])->value('payload'), true));
    expect(json_encode($stored))->not->toContain($this->file)->not->toContain('"image"')->not->toContain('fileAttachment')->not->toContain($this->t['member'])
        ->not->toContain('Mia')
        ->and(json_encode($stored))->toContain('"text":"@"')->toContain('Agenda');

    // This project's list has it; another project's does not.
    expect(array_column(dtList($this, $this->project['id'])['data'], 'id'))->toBe([$saved['id']])
        ->and(dtList($this, $this->other['id'])['data'])->toBe([]);

    $content = $this->getJson(Api::url($this->ws, "project-templates/{$saved['id']}/content"))->assertOk()->json('data');
    expect($content['title'])->toBe('Client kickoff')->and(json_encode($content['body']))->toContain('Agenda');

    $this->actingAs(Api::user($this->t['member2']));
    $page = $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Kickoff 2', 'template' => $saved['id']], Api::key())->assertCreated()->json('data');
    expect($page['version'])->toBe(1)->and(json_encode($page['body']))->toContain('Agenda')->not->toContain($this->file);
});

it('lets only workspace owners and admins save for the whole workspace, never from a private project', function () {
    $this->actingAs(Api::user($this->t['member']));
    $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Shared', 'scope' => 'workspace'], Api::key())->assertForbidden();

    $this->actingAs(Api::user($this->t['admin']));
    $saved = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Shared', 'scope' => 'workspace'], Api::key())->assertCreated()->json('data');
    expect($saved['scope'])->toBe('workspace')->and($saved['project_id'])->toBeNull();
    // Seen from any project of the workspace.
    $this->actingAs(Api::user($this->t['member2']));
    expect(array_column(dtList($this, $this->other['id'])['data'], 'id'))->toBe([$saved['id']]);

    $this->actingAs(Api::user($this->t['owner']));
    $private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret', 'visibility' => 'private'], Api::key())->json('data');
    $secret = $this->postJson(Api::url($this->ws, "projects/{$private['id']}/docs"), ['title' => 'Secret page'], Api::key())->json('data');
    $this->postJson(Api::url($this->ws, "docs/{$secret['id']}/templates"), ['name' => 'Leak', 'scope' => 'workspace'], Api::key())
        ->assertUnprocessable()->assertJsonPath('code', 'template_private_source');
});

it('refuses a project editor who is not its admin, and checks the name (1–60)', function () {
    $this->actingAs(Api::user($this->t['member2']));
    $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Mine', 'scope' => 'project'], Api::key())->assertForbidden();

    $this->actingAs(Api::user($this->t['member']));
    $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => str_repeat('x', 61), 'scope' => 'project'], Api::key())->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => '', 'scope' => 'project'], Api::key())->assertUnprocessable();
    $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Personal', 'scope' => 'personal'], Api::key())->assertUnprocessable();
});

it('renames and deletes a doc template with Undo', function () {
    $this->actingAs(Api::user($this->t['member']));
    $id = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Kickoff', 'scope' => 'project'], Api::key())->assertCreated()->json('data.id');
    $this->patchJson(Api::url($this->ws, "project-templates/{$id}"), ['name' => 'Kickoff v2'])->assertOk()->assertJsonPath('data.name', 'Kickoff v2');

    $undo = $this->deleteJson(Api::url($this->ws, "project-templates/{$id}"))->assertOk()->json('undo_token');
    expect(dtList($this, $this->project['id'])['data'])->toBe([]);
    $this->postJson("/api/v1/undo/{$undo}")->assertSuccessful();
    expect(array_column(dtList($this, $this->project['id'])['data'], 'name'))->toBe(['Kickoff v2']);
});

it('lets a guest editing a project\'s docs start from the built-in templates only; a private project\'s template is 404 to a non-member (review)', function () {
    $this->actingAs(Api::user($this->t['member']));
    $saved = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Kickoff', 'scope' => 'project'], Api::key())->assertCreated()->json('data.id');
    $this->actingAs(Api::user($this->t['owner']));
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch($this->project['version']))->assertOk();
    Api::addToProject($this->ws, $this->t['owner'], $this->project['id'], $this->t['guest'], 'editor');

    $this->actingAs(Api::user($this->t['guest']));
    $list = dtList($this, $this->project['id']);
    expect($list['data'])->toBe([])->and($list['starters'])->toHaveCount(4);
    $this->postJson(Api::url($this->ws, "projects/{$this->project['id']}/docs"), ['title' => 'Spec', 'template' => 'starter:spec'], Api::key())->assertCreated();

    // admin is a workspace admin (sees every project); member2 — an editor before — is taken out of the private project.
    Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->project['id'])->where('sub', $this->t['member2'])->delete());
    $this->actingAs(Api::user($this->t['member2']));
    $this->getJson(Api::url($this->ws, "project-templates/{$saved}/content"))->assertNotFound();
});

it('copies a doc template only for someone who may manage its scope — never as a personal one (review)', function () {
    $this->actingAs(Api::user($this->t['owner']));
    $shared = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Shared', 'scope' => 'workspace'], Api::key())->assertCreated()->json('data.id');
    $this->actingAs(Api::user($this->t['member2']));
    $this->postJson(Api::url($this->ws, "project-templates/{$shared}/duplicate"), ['name' => 'Mine'], Api::key())->assertForbidden();
    $this->actingAs(Api::user($this->t['admin']));
    $copy = $this->postJson(Api::url($this->ws, "project-templates/{$shared}/duplicate"), ['name' => str_repeat('n', 100)], Api::key())->assertCreated()->json('data');
    expect($copy['scope'])->toBe('workspace')->and(mb_strlen($copy['name']))->toBe(60);
});

it('answers 404 for an invisible doc, an invisible project\'s template and another workspace\'s template', function () {
    $this->actingAs(Api::user($this->t['member']));
    $saved = $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'Kickoff', 'scope' => 'project'], Api::key())->assertCreated()->json('data.id');

    $this->actingAs(Api::user($this->t['owner']));
    $this->patchJson(Api::url($this->ws, "projects/{$this->project['id']}"), ['visibility' => 'private'], Api::ifMatch($this->project['version']))->assertOk();
    // admin of the workspace still sees everything; a plain member who is not in the project does not.
    $this->actingAs(Api::user($this->t['guest']));
    $this->postJson(Api::url($this->ws, "docs/{$this->doc['id']}/templates"), ['name' => 'x', 'scope' => 'project'], Api::key())->assertNotFound();

    $this->actingAs(Api::user($this->t['owner']));
    $outsider = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open'], Api::key())->json('data');
    // A project template used in another project: not found there.
    $this->postJson(Api::url($this->ws, "projects/{$outsider['id']}/docs"), ['title' => 'x', 'template' => $saved], Api::key())->assertNotFound();
    $this->postJson(Api::url($this->ws, "projects/{$outsider['id']}/docs"), ['title' => 'x', 'template' => 'starter:nope'], Api::key())->assertNotFound();

    $bravo = Api::team('Bravo');
    $this->actingAs(Api::user($bravo['owner']));
    $theirs = $this->postJson(Api::url($bravo['ws'], 'projects'), ['name' => 'B'], Api::key())->json('data');
    $this->postJson(Api::url($bravo['ws'], "projects/{$theirs['id']}/docs"), ['title' => 'x', 'template' => $saved], Api::key())->assertNotFound();
    $this->getJson(Api::url($bravo['ws'], "project-templates/{$saved}/content"))->assertNotFound();
});
