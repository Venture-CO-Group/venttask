<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
});

function asRole(object $test, string $role): object
{
    return $test->actingAs(Api::user($test->t[$role]));
}

function newProject(object $test, string $by, array $body = []): array
{
    return asRole($test, $by)->postJson(Api::url($test->ws, 'projects'), ['name' => 'P', ...$body], Api::key())->assertCreated()->json('data');
}

function newTask(object $test, string $by, array $body): array
{
    return asRole($test, $by)->postJson(Api::url($test->ws, 'tasks'), ['title' => 'T', ...$body], Api::key())->assertCreated()->json('data');
}

describe('task visibility and roles (ADR-0003, spec 5.2) — M1.1', function () {
    it('keeps a private task to its creator and assignee — not even the workspace owner sees it', function () {
        $task = newTask($this, 'member', ['title' => 'Mine', 'assignee_sub' => $this->t['member2']]);
        $url = Api::url($this->ws, "tasks/{$task['id']}");

        asRole($this, 'member')->getJson($url)->assertOk()->assertJsonPath('data.role', 'editor');
        asRole($this, 'member2')->getJson($url)->assertOk()->assertJsonPath('data.role', 'commenter');
        foreach (['owner', 'admin', 'guest'] as $role) {
            asRole($this, $role)->getJson($url)->assertNotFound();
            asRole($this, $role)->patchJson($url, ['title' => 'x'], Api::ifMatch(1))->assertNotFound();
            asRole($this, $role)->deleteJson($url)->assertNotFound();
        }
    });

    it('lets the assignee of a private task complete it, but not edit it', function () {
        $task = newTask($this, 'member', ['assignee_sub' => $this->t['member2']]);
        $url = Api::url($this->ws, "tasks/{$task['id']}");

        asRole($this, 'member2')->patchJson($url, ['title' => 'x'], Api::ifMatch(1))->assertForbidden();
        asRole($this, 'member2')->patchJson($url, ['completed' => true], Api::ifMatch(1))->assertOk();
    });

    it('hides the tasks of a private project from members who were not added', function () {
        $project = newProject($this, 'member', ['visibility' => 'private', 'template' => 'kanban']);
        $board = asRole($this, 'member')->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json();
        $task = $board['data'][0];
        $subtask = newTask($this, 'member', ['parent_id' => $task['id']]);

        foreach ([$task['id'], $subtask['id']] as $id) {
            asRole($this, 'member2')->getJson(Api::url($this->ws, "tasks/{$id}"))->assertNotFound();
            asRole($this, 'admin')->getJson(Api::url($this->ws, "tasks/{$id}"))->assertOk();
        }
        asRole($this, 'member2')->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->assertNotFound();
        asRole($this, 'member2')->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'parent_id' => $task['id']], Api::key())->assertNotFound();
    });

    it('lets a guest commenter complete only the task assigned to them', function () {
        $project = newProject($this, 'member', ['template' => 'kanban']);
        Api::addToProject($this->ws, $this->t['owner'], $project['id'], $this->t['guest'], 'commenter');
        $section = asRole($this, 'member')->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json('sections.0.id');
        $theirs = newTask($this, 'member', ['project_id' => $project['id'], 'section_id' => $section, 'assignee_sub' => $this->t['guest']]);
        $other = newTask($this, 'member', ['project_id' => $project['id'], 'section_id' => $section]);

        asRole($this, 'guest')->getJson(Api::url($this->ws, "tasks/{$other['id']}"))->assertOk()->assertJsonPath('data.role', 'commenter');
        asRole($this, 'guest')->patchJson(Api::url($this->ws, "tasks/{$other['id']}"), ['completed' => true], Api::ifMatch(1))->assertForbidden();
        asRole($this, 'guest')->patchJson(Api::url($this->ws, "tasks/{$theirs['id']}"), ['title' => 'x'], Api::ifMatch(1))->assertForbidden();
        asRole($this, 'guest')->patchJson(Api::url($this->ws, "tasks/{$theirs['id']}"), ['completed' => true], Api::ifMatch(1))->assertOk();
        asRole($this, 'guest')->postJson(Api::url($this->ws, 'tasks'), ['title' => 'x', 'project_id' => $project['id'], 'section_id' => $section], Api::key())->assertForbidden();
        asRole($this, 'guest')->deleteJson(Api::url($this->ws, "tasks/{$other['id']}"))->assertForbidden();
    });

    it('lets a guest keep private tasks of their own (spec 5.3)', function () {
        $task = newTask($this, 'guest', ['title' => 'Guest note']);

        asRole($this, 'guest')->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->assertOk();
    });

    it('makes a viewer read-only and an archived project read-only for everyone', function () {
        $project = newProject($this, 'member', ['template' => 'kanban']);
        asRole($this, 'member')->patchJson(Api::url($this->ws, "projects/{$project['id']}"), ['member_default_role' => 'viewer'], Api::ifMatch(1))->assertOk();
        $task = asRole($this, 'member')->getJson(Api::url($this->ws, "projects/{$project['id']}/tasks"))->json('data.0');

        asRole($this, 'member2')->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['title' => 'x'], Api::ifMatch(1))->assertForbidden();

        asRole($this, 'member')->patchJson(Api::url($this->ws, "projects/{$project['id']}"), ['archived' => true], Api::ifMatch(2))->assertOk();
        asRole($this, 'owner')->patchJson(Api::url($this->ws, "tasks/{$task['id']}"), ['title' => 'x'], Api::ifMatch(1))->assertForbidden();
        asRole($this, 'owner')->getJson(Api::url($this->ws, "tasks/{$task['id']}"))->assertOk()->assertJsonPath('data.role', 'viewer');
        // The project admin can still unarchive it.
        asRole($this, 'member')->patchJson(Api::url($this->ws, "projects/{$project['id']}"), ['archived' => false], Api::ifMatch(3))->assertOk();
    });

    it('shows each user only the trash they may restore', function () {
        $private = newTask($this, 'member', ['title' => 'Private gone']);
        asRole($this, 'member')->deleteJson(Api::url($this->ws, "tasks/{$private['id']}"))->assertOk();
        $project = newProject($this, 'member', ['name' => 'Gone']);
        asRole($this, 'member')->deleteJson(Api::url($this->ws, "projects/{$project['id']}"))->assertOk();

        asRole($this, 'member')->getJson(Api::url($this->ws, 'trash'))->assertJsonPath('tasks.*.title', ['Private gone'])->assertJsonPath('projects.*.name', ['Gone']);
        asRole($this, 'member2')->getJson(Api::url($this->ws, 'trash'))->assertJsonPath('tasks', [])->assertJsonPath('projects', []);
        asRole($this, 'admin')->getJson(Api::url($this->ws, 'trash'))->assertJsonPath('tasks', [])->assertJsonPath('projects.*.name', ['Gone']);
    });
});
