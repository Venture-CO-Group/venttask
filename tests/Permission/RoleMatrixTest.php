<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

$roles = ['owner', 'admin', 'member', 'guest'];

/*
 * Workspace roles × actions (spec 5.3). A cell is a real test once its feature exists; until then
 * it is a todo (an acceptance criterion — never deleted, only replaced by a test).
 */
$implemented = [
    // M1.1
    // false = refused while visible (403); 404 = the resource does not exist for this role.
    'projects.create' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    'projects.view_private_uninvited' => ['owner' => true, 'admin' => true, 'member' => 404, 'guest' => 404],
    'tasks.private.manage' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => true],
];
$pending = [
    'billing.manage', 'members.invite', 'guests.invite', 'members.change_role', 'members.remove',
    'labels.manage', 'import.run', 'export.workspace', 'workspace.delete',
];

/** Performs the action as $role; true = allowed (2xx), otherwise the refusal status. */
function workspaceAction(object $test, string $action, string $role): bool|int
{
    $t = $test->t;
    $test->actingAs(Api::user($t[$role]));

    $response = match ($action) {
        'projects.create' => $test->postJson(Api::url($t['ws'], 'projects'), ['name' => 'P'], Api::key()),
        'projects.view_private_uninvited' => $test->getJson(Api::url($t['ws'], "projects/{$test->private['id']}")),
        'tasks.private.manage' => (function () use ($test, $t) {
            $task = $test->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Mine'], Api::key());
            if (! $task->isSuccessful()) {
                return $task;
            }

            return $test->patchJson(Api::url($t['ws'], 'tasks/'.$task->json('data.id')), ['completed' => true], Api::ifMatch(1));
        })(),
    };

    return $response->isSuccessful() ? true : $response->status();
}

beforeEach(function () {
    $this->t = Api::team();
    // A private project of member2, whom nobody else was added to.
    $this->private = $this->actingAs(Api::user($this->t['member2']))
        ->postJson(Api::url($this->t['ws'], 'projects'), ['name' => 'Private', 'visibility' => 'private'], Api::key())->json('data');
});

foreach ($roles as $role) {
    foreach ($implemented as $action => $expected) {
        it("decides {$action} for {$role} as in spec 5.3", function () use ($action, $role, $expected) {
            expect(workspaceAction($this, $action, $role))->toBe($expected[$role]);
        });
    }
    foreach ($pending as $action) {
        it("decides {$action} for {$role} as in spec 5.3 — M3.2")->todo();
    }
}

/*
 * Project roles × task actions (spec 5.2), on a workspace project with one task assigned to the
 * actor and one assigned to nobody.
 */
$projectRoles = ['admin', 'editor', 'commenter', 'viewer'];
$projectMatrix = [
    'task.create' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.edit' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.complete_own' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'task.complete_other' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.move' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.delete' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'section.manage' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'project.update' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
];

foreach ($projectRoles as $projectRole) {
    foreach ($projectMatrix as $action => $expected) {
        it("decides {$action} for project {$projectRole} as in spec 5.2", function () use ($action, $projectRole, $expected) {
            $t = $this->t;
            $ws = $t['ws'];
            // member2 owns the project; member gets the role under test.
            $this->actingAs(Api::user($t['member2']));
            $project = $this->postJson(Api::url($ws, 'projects'), ['name' => 'Roles', 'visibility' => 'private', 'template' => 'kanban'], Api::key())->json('data');
            $sections = $this->getJson(Api::url($ws, "projects/{$project['id']}/tasks"))->json('sections');
            Api::addToProject($ws, $t['owner'], $project['id'], $t['member'], $projectRole);
            $mine = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Mine', 'project_id' => $project['id'], 'section_id' => $sections[0]['id'], 'assignee_sub' => $t['member']], Api::key())->json('data');
            $other = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Other', 'project_id' => $project['id'], 'section_id' => $sections[0]['id']], Api::key())->json('data');

            $this->actingAs(Api::user($t['member']));
            $response = match ($action) {
                'task.create' => $this->postJson(Api::url($ws, 'tasks'), ['title' => 'New', 'project_id' => $project['id'], 'section_id' => $sections[0]['id']], Api::key()),
                'task.edit' => $this->patchJson(Api::url($ws, "tasks/{$other['id']}"), ['title' => 'Edited'], Api::ifMatch(1)),
                'task.complete_own' => $this->patchJson(Api::url($ws, "tasks/{$mine['id']}"), ['completed' => true], Api::ifMatch(1)),
                'task.complete_other' => $this->patchJson(Api::url($ws, "tasks/{$other['id']}"), ['completed' => true], Api::ifMatch(1)),
                'task.move' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/move"), ['project_id' => $project['id'], 'section_id' => $sections[1]['id']]),
                'task.delete' => $this->deleteJson(Api::url($ws, "tasks/{$other['id']}")),
                'section.manage' => $this->postJson(Api::url($ws, "projects/{$project['id']}/sections"), ['name' => 'S'], Api::key()),
                'project.update' => $this->patchJson(Api::url($ws, "projects/{$project['id']}"), ['name' => 'R'], Api::ifMatch(1)),
            };

            // Visible either way: a refusal is 403, never 404.
            expect($response->status())->toBe($expected[$projectRole] ? $response->status() : 403)
                ->and($response->isSuccessful())->toBe($expected[$projectRole]);
        });
    }
}
