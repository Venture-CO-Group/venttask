<?php

declare(strict_types=1);

use App\Modules\Api\Domain\Contracts\DnsResolver;
use App\Modules\Files\Application\Actions\CloudDriveConnections;
use App\Modules\Files\Domain\Contracts\CloudDriveLinker;
use App\Modules\Files\Domain\Contracts\FileStorage;
use App\Modules\Files\Infrastructure\FakeFileStorage;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secret;
use App\Modules\Tasks\Domain\Contracts\ClaudeAssistant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\Api;
use Tests\Support\FakeClaudeAssistant;
use Tests\Support\FakeCloudDriveLinker;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeSecretSealer;
use Tests\Support\Tenancy;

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
    // M3.1 / M3.2
    'members.invite' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    'guests.invite' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    'guests.invite_as_project_admin' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    'members.change_role' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    'members.change_owner_role' => ['owner' => 409, 'admin' => 403, 'member' => 403, 'guest' => 403],
    'members.remove' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    'members.list' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    'invitations.list' => ['owner' => true, 'admin' => true, 'member' => false, 'guest' => 403],
    'invite_link.manage' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    'ownership.transfer' => ['owner' => true, 'admin' => 403, 'member' => 403, 'guest' => 403],
    // M3.4
    'labels.manage' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    // M4.1
    'import.run' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    // M4.4
    'export.workspace' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    // M6.1 N4: folders are workspace-level, owners and admins manage them (create, rename, delete, move into).
    'folders.manage' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    'folders.move_project' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 404],
    // M6.1 N3: favourites are personal — anyone who sees the project.
    'favorites.manage' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 404],
    // M6.3 N8: capacity — owners and admins set anyone's, a member their own, a guest nobody's.
    'capacity.own' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    // A guest does not see the members: anyone else's capacity does not exist for them (404).
    'capacity.others' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 404],
    // M6.3 N8, N9: everyone reads the Workload and the Dashboard (of what they can see).
    'workload.read' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => true],
    'dashboard.read' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => true],
    // M6.4 T5: everyone exports their own time (the tasks they still see); a project's is its admin's.
    'time.export_own' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => true],
    // M6.5 T6: templates — workspace ones are owners' and admins' (save, rename, delete); everyone but a
    // guest saves a personal one and uses them; a guest never sees a template (the open project is not theirs: 404).
    'templates.list' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    'templates.save_workspace' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 404],
    'templates.save_personal' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 404],
    'templates.manage_workspace' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 404],
    'templates.new_project' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    // M7.2 (b): a doc saved for the whole workspace — owners and admins (Figma 167:26654 dev note 2); a guest does not see the open project (404).
    'doc_templates.save_workspace' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 404],
    // M6.8 I1 / I2: my own calendar feed and e-mail address — every role (a guest's feed has only what they see).
    'integrations.manage' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => true],
    // M6.8 G1: the workspace's own integrations — owners and admins change them, members read them,
    // guests have no settings; my Google account is mine in every role (Drive on or not).
    'integrations.workspace_manage' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    'integrations.workspace_read' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 404],
    'drive.account' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => true],
    // M6.9: the Claude AI switch is the owners' and admins'; once on, everyone but a guest asks it.
    'ai.toggle' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    // M7.9 (ADR-0023): "Allow public board links" — owners and admins switch it; members read it, guests have no settings.
    'public_boards.toggle' => ['owner' => true, 'admin' => true, 'member' => 403, 'guest' => 403],
    'public_boards.read' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 404],
    'ai.use' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    // M7.12 (ADR-0025): AI on one task (their own one here) is never a guest's — 403 before anything is read.
    'ai.breakdown_own' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    'ai.summary_own' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    // M6.12 (spec 5.1): only the owner deletes the workspace (another workspace's: 404, WorkspaceDeletionTest).
    'workspace.delete' => ['owner' => true, 'admin' => 403, 'member' => 403, 'guest' => 403],
    // M7.13 (ADR-0026): a task copied into another of my workspaces — everyone who sees it, but a
    // guest does not take a task out of the workspace (as with templates).
    'tasks.copy_to_workspace' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 403],
    // M7.6 (ADR-0020): personal API keys — everyone but a guest makes their own (a guest has none: 404);
    // owners and admins see and revoke everyone's, a member never sees another's (404).
    'api_token.manage_own' => ['owner' => true, 'admin' => true, 'member' => true, 'guest' => 404],
    'api_token.manage_other' => ['owner' => true, 'admin' => true, 'member' => 404, 'guest' => 404],
    // M7.7 (ADR-0021): webhooks are the owners' and admins'; for anyone else they do not exist (404).
    'webhooks.manage' => ['owner' => true, 'admin' => true, 'member' => 404, 'guest' => 404],
    'webhooks.create' => ['owner' => true, 'admin' => true, 'member' => 404, 'guest' => 404],
];
/** Acceptance criteria of later packages: each becomes a real cell with its feature. */
$pending = [
    'billing.manage' => 'M5.1',
];

/** Performs the action as $role; true = allowed (2xx), otherwise the refusal status. */
function workspaceAction(object $test, string $action, string $role): bool|int
{
    $test->open ??= $test->actingAs(Api::user($test->t['owner']))->postJson(Api::url($test->t['ws'], 'projects'), ['name' => 'Open'], Api::key())->json('data');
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
        'members.invite' => $test->postJson(Api::url($t['ws'], 'invitations'), ['emails' => ["{$role}-m@example.test"], 'role' => 'member'], Api::key()),
        'guests.invite' => $test->postJson(Api::url($t['ws'], 'invitations'), ['emails' => ["{$role}-g@example.test"], 'role' => 'guest'], Api::key()),
        'guests.invite_as_project_admin' => (function () use ($test, $t, $role) {
            if ($role !== 'owner') {
                Api::addToProject($t['ws'], $t['owner'], $test->open['id'], $t[$role], 'admin'); // the creator already is
            }

            return $test->postJson(Api::url($t['ws'], 'invitations'), ['emails' => ["{$role}-pg@example.test"], 'role' => 'guest', 'projects' => [['id' => $test->open['id'], 'role' => 'commenter']]], Api::key());
        })(),
        'members.change_role' => $test->patchJson(Api::url($t['ws'], "members/{$t['member2']}"), ['role' => 'guest']),
        'members.change_owner_role' => $test->patchJson(Api::url($t['ws'], "members/{$t['owner']}"), ['role' => 'member']),
        'members.remove' => $test->deleteJson(Api::url($t['ws'], "members/{$t['member2']}"), ['tasks' => 'unassign']),
        'members.list' => $test->getJson(Api::url($t['ws'], 'members/overview')),
        'invitations.list' => (function () use ($test, $t) {
            $res = $test->getJson(Api::url($t['ws'], 'members/overview'));

            return $res->isSuccessful() && $res->json('data.invite_link') === null ? response()->json([], 299) : $res;
        })(),
        'invite_link.manage' => $test->postJson(Api::url($t['ws'], 'invite-link'), ['allowed_domain' => null], Api::key()),
        'ownership.transfer' => $test->postJson(Api::url($t['ws'], 'ownership'), ['to' => $t['member2']]),
        'labels.manage' => $test->postJson(Api::url($t['ws'], 'labels'), ['name' => "L-{$role}", 'color' => 'task'], Api::key()),
        'import.run' => $test->postJson(Api::url($t['ws'], 'imports'), [], Api::key()),
        'export.workspace' => $test->postJson(Api::url($t['ws'], 'exports'), [], Api::key()),
        'folders.manage' => $test->postJson(Api::url($t['ws'], 'folders'), ['name' => "F-{$role}"], Api::key()),
        'folders.move_project' => (function () use ($test, $t, $role) {
            $folder = Api::inScope($t['ws'], $t['owner'], function () use ($t) {
                $id = (string) Str::ulid();
                DB::table('project_folders')->insert(['id' => $id, 'workspace_id' => $t['ws']['id'], 'name' => 'F', 'created_by' => $t['owner'], 'created_at' => now(), 'updated_at' => now()]);

                return $id;
            });
            $test->actingAs(Api::user($t[$role]));

            return $test->patchJson(Api::url($t['ws'], "projects/{$test->open['id']}"), ['folder_id' => $folder], Api::ifMatch((int) $test->open['version']));
        })(),
        'favorites.manage' => $test->putJson(Api::url($t['ws'], "favorites/{$test->open['id']}")),
        'capacity.own' => $test->putJson(Api::url($t['ws'], "capacity/{$t[$role]}"), ['hours_per_week' => 32]),
        'capacity.others' => $test->putJson(Api::url($t['ws'], "capacity/{$t['member2']}"), ['hours_per_week' => 32]),
        'workload.read' => $test->getJson(Api::url($t['ws'], 'workload')),
        'dashboard.read' => $test->getJson(Api::url($t['ws'], 'dashboard')),
        'time.export_own' => $test->get(Api::url($t['ws'], 'time-entries/export')),
        'templates.list' => $test->getJson(Api::url($t['ws'], 'project-templates')),
        'integrations.manage' => $test->postJson(Api::url($t['ws'], 'me/integrations/calendar'), [], Api::key()),
        'integrations.workspace_manage' => $test->patchJson(Api::url($t['ws'], 'workspace-integrations/google_drive'), ['enabled' => true, 'allowed_domains' => ['ventureco.group']]),
        'integrations.workspace_read' => $test->getJson(Api::url($t['ws'], 'workspace-integrations')),
        'drive.account' => $test->getJson(Api::url($t['ws'], 'me/drive')),
        'ai.toggle' => $test->patchJson(Api::url($t['ws'], 'workspace-integrations/ai'), ['enabled' => true]),
        'public_boards.toggle' => $test->patchJson(Api::url($t['ws'], 'public-board-settings'), ['enabled' => false]),
        'public_boards.read' => $test->getJson(Api::url($t['ws'], 'public-board-settings')),
        'ai.use' => (function () use ($test, $t, $role) {
            $ai = new FakeClaudeAssistant;
            $ai->willPlan([['name' => 'create_task', 'input' => ['ref' => 't1', 'title' => 'From AI', 'project_id' => $test->open['id']]]]);
            app()->instance(ClaudeAssistant::class, $ai);
            $test->actingAs(Api::user($t['owner']))->patchJson(Api::url($t['ws'], 'workspace-integrations/ai'), ['enabled' => true])->assertOk();
            RateLimiter::clear('ai:workspace:'.$t['ws']['id']);

            return $test->actingAs(Api::user($t[$role]))->postJson(Api::url($t['ws'], 'assistant/plan'), ['prompt' => 'Add a task'], Api::key());
        })(),
        'ai.breakdown_own', 'ai.summary_own' => (function () use ($test, $t, $role, $action) {
            $summary = $action === 'ai.summary_own';
            $ai = new FakeClaudeAssistant;
            $ai->willPlan($summary ? [['name' => 'propose_summary', 'input' => ['bullets' => ['Fine']]]] : [['name' => 'add_subtasks', 'input' => ['subtasks' => [['title' => 'Step']]]]]);
            app()->instance(ClaudeAssistant::class, $ai);
            $test->actingAs(Api::user($t['owner']))->patchJson(Api::url($t['ws'], 'workspace-integrations/ai'), ['enabled' => true])->assertOk();
            RateLimiter::clear('ai:workspace:'.$t['ws']['id']);
            RateLimiter::clear('ai:user:'.$t[$role]);
            $task = $test->actingAs(Api::user($t[$role]))->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Mine'], Api::key())->json('data.id')
                ?? $test->actingAs(Api::user($t['owner']))->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'For the guest', 'assignee_sub' => $t[$role]], Api::key())->json('data.id');

            return $test->actingAs(Api::user($t[$role]))->postJson(Api::url($t['ws'], "assistant/tasks/{$task}/".($summary ? 'summary' : 'breakdown')), [], Api::key());
        })(),
        'templates.save_workspace' => $test->postJson(Api::url($t['ws'], "projects/{$test->open['id']}/templates"), ['name' => 'T', 'scope' => 'workspace'], Api::key()),
        'templates.save_personal' => $test->postJson(Api::url($t['ws'], "projects/{$test->open['id']}/templates"), ['name' => 'T', 'scope' => 'personal'], Api::key()),
        'templates.manage_workspace' => (function () use ($test, $t, $role) {
            $test->actingAs(Api::user($t['owner']));
            $id = $test->postJson(Api::url($t['ws'], "projects/{$test->open['id']}/templates"), ['name' => 'Shared', 'scope' => 'workspace'], Api::key())->assertCreated()->json('data.id');
            $test->actingAs(Api::user($t[$role]));

            return $test->deleteJson(Api::url($t['ws'], "project-templates/{$id}"));
        })(),
        'workspace.delete' => $test->postJson(Api::url($t['ws'], 'deletion'), ['name' => 'Alpha'], Api::key()),
        'tasks.copy_to_workspace' => (function () use ($test, $t, $role) {
            $test->actingAs(Api::user($t['owner']));
            $task = $test->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Out', 'project_id' => $test->open['id']], Api::key())->assertCreated()->json('data.id');
            Api::addToProject($t['ws'], $t['owner'], $test->open['id'], $t['guest'], 'editor'); // the guest sees it
            $target = Tenancy::workspace("Target {$role}", [$t[$role] => 'owner']);
            $test->actingAs(Api::user($t[$role]));

            return $test->postJson(Api::url($t['ws'], "tasks/{$task}/copy-to-workspace"), ['workspace_id' => $target['id']], Api::key());
        })(),
        'webhooks.manage' => $test->getJson(Api::url($t['ws'], 'webhooks')),
        'webhooks.create' => (function () use ($test, $t) {
            app()->instance(SecretSealer::class, new FakeSecretSealer);
            app()->instance(DnsResolver::class, (new FakeDnsResolver)->set('hooks.example.com', ['93.184.216.34']));

            return $test->postJson(Api::url($t['ws'], 'webhooks'), ['url' => 'https://hooks.example.com/in', 'events' => ['task.created']], Api::key());
        })(),
        'templates.new_project' => $test->postJson(Api::url($t['ws'], 'projects/from-template'), ['template' => 'starter:kanban'], Api::key()),
        'api_token.manage_own' => $test->postJson(Api::url($t['ws'], 'api-tokens'), ['name' => "K-{$role}", 'scope' => 'read'], Api::key()),
        'api_token.manage_other' => (function () use ($test, $t, $role) {
            $test->actingAs(Api::user($t['member2']));
            $id = $test->postJson(Api::url($t['ws'], 'api-tokens'), ['name' => 'Theirs', 'scope' => 'read'], Api::key())->assertCreated()->json('data.id');
            $test->actingAs(Api::user($t[$role]));

            return $test->deleteJson(Api::url($t['ws'], "api-tokens/{$id}"));
        })(),
        'doc_templates.save_workspace' => (function () use ($test, $t, $role) {
            $test->actingAs(Api::user($t['owner']));
            $doc = $test->postJson(Api::url($t['ws'], "projects/{$test->open['id']}/docs"), ['title' => 'Kickoff'], Api::key())->assertCreated()->json('data.id');
            $test->actingAs(Api::user($t[$role]));

            return $test->postJson(Api::url($t['ws'], "docs/{$doc}/templates"), ['name' => 'Kickoff', 'scope' => 'workspace'], Api::key());
        })(),
    };
    if ($response->status() === 299) {
        return false; // answered, but without what only admins see
    }

    return $response->isSuccessful() ? true : $response->status();
}

/** M6.8 G1: Google faked, Drive on in the workspace, $who's Google account connected; acts as $who. */
function rmDrive(object $test, array $t, ?string $who = null): void
{
    $drive = new FakeCloudDriveLinker;
    $drive->put('1DocDocDocDocDoc0', 'Copy deck');
    app()->instance(CloudDriveLinker::class, $drive);
    app()->instance(SecretSealer::class, $sealer = new FakeSecretSealer);
    $test->actingAs(Api::user($t['owner']))->patchJson(Api::url($t['ws'], 'workspace-integrations/google_drive'), ['enabled' => true])->assertOk();
    $who ??= $t['member'];
    $id = (string) Str::ulid();
    DB::table('oauth_connections')->insert(['id' => $id, 'sub' => $who, 'provider' => 'google', 'scopes' => 'https://www.googleapis.com/auth/drive.file', 'refresh_token_sealed' => $sealer->seal(new Secret('refresh-rm'), CloudDriveConnections::aad('google', $who, $id)), 'created_at' => now(), 'updated_at' => now()]);
    $test->actingAs(Api::user($who));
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
    foreach ($pending as $action => $package) {
        it("decides {$action} for {$role} as in spec 5.3 — {$package}")->todo();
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
    'comment.post' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'file.attach' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    // M6.8 G1: linking from Google Drive is attaching (commenter and up); the one who linked or an editor removes.
    'drive.link' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'drive.unlink_other' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.label' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'field.define' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // M6.2: the approval's assignee decides (like completing their own task); nobody decides for them.
    'approval.decide_own' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'approval.decide_other' => ['admin' => false, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // M7.2a (owner, 2026-12-02): any of its assignees decides — the second one too.
    'approval.decide_secondary' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    // M7.2a (ADR-0027): the assignee list is a task edit (PUT …/assignees).
    'task.assignees' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M7.2a: the picker's "who may be assigned here" — for those who assign.
    'task.assignable' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M6.10: after a rejection an editor (or the requester, see TaskLevelTest) asks for the decision again.
    'approval.ask_again' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.convert' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.duplicate' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'task.follow_up' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // Reminders are personal: anyone who sees the task keeps their own.
    'reminder.manage' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.2 T9: reading a task link is seeing the task — every role that sees it gets the chip.
    'task.ref_read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.3 N6: admins and editors post a status update; everyone who sees the project reads them.
    'status.post' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false], // M6.10: admins only (Figma 154:26167)
    'status.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.3 N2: the card appearance everyone starts from is the project admin's (a person overrides it for themselves).
    'card.defaults' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'card.own' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.3 N8: dragging in the Workload reschedules and hands over — the task PATCH, editors and up.
    'workload.drag' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'workload.project' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'dashboard.project' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.4 T5: logging time is working on the task (commenter and up, like a comment); the entry is
    // its author's alone — nobody edits another's; the project admin reads (exports) everyone's.
    'time.log' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'time.timer' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'time.edit_own' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'time.edit_other' => ['admin' => false, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'time.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'time.read_all' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // M6.10 (Figma 155:26137, 155:26037): "Stop it & start here" is a start; the scoped CSV is everyone's own (the admin's: everyone's).
    'time.take_over' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'time.export_scoped' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.5 T6: a task template goes in where tasks are made; anyone who sees a task saves it for themselves.
    'template.apply_task' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'template.save_task' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'template.save_project' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.10 (Figma 156:26299, 156:26037): a "This project" task template is saved where tasks are made; one
    // made by someone else is managed by the project admin (and its author); duplicating and exporting the
    // project is for whoever sees it (a member of the workspace creates the copy).
    'template.save_task_project' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'template.manage_project_other' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // Closing review (security #3): duplicating copies the project's content — editors and up.
    'project.duplicate' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'project.export' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.6 E1: messages — commenters and up post, reply and react; the author edits their own; the author
    // or the project admin deletes; the project admin pins. Everyone who sees the project reads.
    'post.create' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'post.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'post.edit_own' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'post.edit_other' => ['admin' => false, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'post.delete_other' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'post.pin' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'post.react' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'post.reply' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    // M6.10 (extra 1, Figma 157:26224): a post's files — its author attaches (commenter and up); nobody
    // attaches to someone else's post; the uploader or the project admin removes; everyone who sees it downloads (clean).
    'post.attach_own' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'post.attach_other' => ['admin' => false, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'post.file_remove_other' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'post.file_download' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.6 E2: docs — editors and up create, save, move, delete and restore a version; everyone reads.
    'doc.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'doc.create' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.edit' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.delete' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.restore' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M6.10 (extra 8, Figma 157:26356): duplicate and "Move to…" are writing the tree, editors and up.
    'doc.duplicate' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.move' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M6.13 (H57 7): the doc trash — who may delete pages sees and restores them.
    'doc.trash' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.untrash' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M7.2 (b, c): a page from a template and images / attachments on a page are writing the page
    // (editors and up); everyone who reads the page sees and downloads its clean files; "This
    // project" templates are the project admin's (Figma 167:26654 dev notes 1–4).
    'doc.from_template' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.save_template_project' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'doc.attach' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.file_remove' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'doc.file_states' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'doc.file_download' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M6.6 E3: public forms — the project admin (and workspace owner / admin) only; the link is theirs to hand out.
    'form.manage' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'form.read' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // M6.10 extra 9: duplicating a form hands out a new public link — the form's managers only.
    'form.duplicate' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // M7.9 (ADR-0023): the public board link — the project admin (and workspace owner / admin) only: they hand it out.
    'board_link.create' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'board_link.read' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'board_link.manage' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'board_link.update' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'board_link.disable' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // M6.6 E4: proofing — everyone who sees the task reads the pins; commenters and up pin and reply; the
    // pin's author or an editor resolves; an editor makes a subtask; the author or the project admin deletes.
    'pin.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'pin.create' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'pin.reply' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'pin.resolve_other' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // H66 (1): marking a pin (note / changes needed / question) — as resolving: its author or an editor.
    'pin.kind_other' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'pin.subtask' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'pin.delete_other' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    // M7.3 (Figma 167:26610 dev notes 2–4): saved views — everyone who sees the project reads the shared
    // ones; commenters and up keep personal ones; editors and up save, change, reorder and delete shared ones.
    'view.read_shared' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'view.save_personal' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'view.save_shared' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'view.update_shared' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'view.delete_shared' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // My own personal view: written while I may comment there (a viewer reads it only).
    'view.update_personal' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    'view.delete_personal' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => false],
    // M7.10 (ADR-0024): shared editing of a task description — whoever sees the task follows it
    // live (state, pull); who may edit the task writes (updates, snapshots, checkpoints).
    'crdt.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'crdt.write' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M7.13 (ADR-0026): copying a task out needs only to see it (the workspace role decides the
    // rest); copying one in from another workspace is adding a task here — editors and up.
    'task.copy_to_workspace' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'task.copy_into_project' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M7.12 (ADR-0025): a breakdown is for who may create subtasks; a summary for whoever sees the task.
    'ai.breakdown' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'ai.summary' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    // M7.14 (Figma 167:26650 dev note 4): a Claude project link — everyone who sees the project or
    // task sees the chip; editors and up link, edit and unlink (with an Undo).
    'claude_link.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'claude_link.project' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'claude_link.task' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    'claude_link.unlink_other' => ['admin' => true, 'editor' => true, 'commenter' => false, 'viewer' => false],
    // M7.8 (ADR-0022): automations — everyone who sees the project reads the rules and their run log;
    // the project admin (and the workspace owner / admin) creates, edits, switches, duplicates and deletes.
    'automation.read' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'automation.runs' => ['admin' => true, 'editor' => true, 'commenter' => true, 'viewer' => true],
    'automation.manage' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'automation.edit' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
    'automation.delete' => ['admin' => true, 'editor' => false, 'commenter' => false, 'viewer' => false],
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
            $askMe = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Approve', 'type' => 'approval', 'project_id' => $project['id'], 'assignee_sub' => $t['member']], Api::key())->json('data');
            $askOther = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Approve', 'type' => 'approval', 'project_id' => $project['id'], 'assignee_sub' => $t['member2']], Api::key())->json('data');
            $askBoth = $this->postJson(Api::url($ws, 'tasks'), ['title' => 'Approve together', 'type' => 'approval', 'project_id' => $project['id'], 'assignee_sub' => $t['member2']], Api::key())->json('data');
            $this->putJson(Api::url($ws, "tasks/{$askBoth['id']}/assignees"), ['assignees' => [$t['member2'], $t['member']]], Api::ifMatch(1))->assertOk();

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
                'comment.post' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi']]]]]], Api::key()),
                'task.label' => $this->putJson(Api::url($ws, "tasks/{$other['id']}/labels"), ['label_ids' => []]),
                'field.define' => $this->postJson(Api::url($ws, "projects/{$project['id']}/fields"), ['name' => 'F', 'type' => 'text'], Api::key()),
                'approval.decide_own' => $this->postJson(Api::url($ws, "tasks/{$askMe['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(1)),
                'approval.decide_other' => $this->postJson(Api::url($ws, "tasks/{$askOther['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(1)),
                'approval.decide_secondary' => $this->postJson(Api::url($ws, "tasks/{$askBoth['id']}/approval"), ['decision' => 'approved'], Api::ifMatch(2)),
                'task.assignable' => $this->getJson(Api::url($ws, "projects/{$project['id']}/assignable")),
                'task.assignees' => $this->putJson(Api::url($ws, "tasks/{$other['id']}/assignees"), ['assignees' => [$t['member2'], $t['member']]], Api::ifMatch(1)),
                'approval.ask_again' => (function () use ($ws, $t, $askOther) {
                    $this->actingAs(Api::user($t['member2']));
                    $this->postJson(Api::url($ws, "tasks/{$askOther['id']}/approval"), ['decision' => 'rejected'], Api::ifMatch(1))->assertOk();
                    $this->actingAs(Api::user($t['member']));

                    return $this->postJson(Api::url($ws, "tasks/{$askOther['id']}/approval/ask-again"), [], Api::ifMatch(2));
                })(),
                'task.convert' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/convert"), ['to' => 'milestone'], Api::ifMatch(1)),
                'task.duplicate' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/duplicate"), ['title' => 'Copy'], Api::key()),
                'task.follow_up' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/follow-up"), ['title' => 'Next'], Api::key()),
                'reminder.manage' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/reminders"), ['remind_at' => now()->addDay()->toIso8601ZuluString()], Api::key()),
                'task.ref_read' => $this->getJson(Api::url($ws, "task-refs?ids[]={$other['id']}"))->assertJsonPath('data.0.restricted', false),
                'status.post' => $this->postJson(Api::url($ws, "projects/{$project['id']}/status-updates"), ['status' => 'at_risk', 'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]]], Api::key()),
                'status.read' => $this->getJson(Api::url($ws, "projects/{$project['id']}/status-updates")),
                'card.defaults' => $this->patchJson(Api::url($ws, "projects/{$project['id']}"), ['card_defaults' => ['files' => false]], Api::ifMatch(1)),
                'card.own' => $this->putJson(Api::url($ws, "projects/{$project['id']}/view-preferences"), ['card' => ['files' => false], 'lanes' => ['by' => 'assignee']]),
                'file.attach' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/files"), ['name' => 'a.txt', 'mime' => 'text/plain', 'bytes' => 3], Api::key()),
                'drive.link' => (function () use ($ws, $t, $other) {
                    rmDrive($this, $t);

                    return $this->postJson(Api::url($ws, "tasks/{$other['id']}/drive-links"), ['ids' => ['1DocDocDocDocDoc0']], Api::key());
                })(),
                'drive.unlink_other' => (function () use ($ws, $t, $other) {
                    rmDrive($this, $t, $t['member2']);
                    $id = $this->postJson(Api::url($ws, "tasks/{$other['id']}/drive-links"), ['ids' => ['1DocDocDocDocDoc0']], Api::key())->assertCreated()->json('data.0.id');
                    $this->actingAs(Api::user($t['member']));

                    return $this->deleteJson(Api::url($ws, "drive-links/{$id}"));
                })(),
                'workload.drag' => $this->patchJson(Api::url($ws, "tasks/{$other['id']}"), ['due_on' => now()->addWeek()->toDateString(), 'assignee_sub' => $t['member']], Api::ifMatch(1)),
                'workload.project' => $this->getJson(Api::url($ws, "workload?project={$project['id']}")),
                'dashboard.project' => $this->getJson(Api::url($ws, "dashboard?project={$project['id']}")),
                'time.log' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/time-entries"), ['minutes' => 30], Api::key()),
                'time.timer' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/timer"), [], Api::key()),
                'time.edit_own' => (function () use ($ws, $other) {
                    $entry = $this->postJson(Api::url($ws, "tasks/{$other['id']}/time-entries"), ['minutes' => 30], Api::key());

                    return $entry->isSuccessful() ? $this->patchJson(Api::url($ws, "tasks/{$other['id']}/time-entries/".$entry->json('data.id')), ['minutes' => 45]) : $entry;
                })(),
                'time.edit_other' => (function () use ($ws, $other, $t) {
                    $this->actingAs(Api::user($t['member2']));
                    $entry = $this->postJson(Api::url($ws, "tasks/{$other['id']}/time-entries"), ['minutes' => 30], Api::key())->assertCreated()->json('data.id');
                    $this->actingAs(Api::user($t['member']));

                    return $this->patchJson(Api::url($ws, "tasks/{$other['id']}/time-entries/{$entry}"), ['minutes' => 45]);
                })(),
                'time.read' => $this->getJson(Api::url($ws, "tasks/{$other['id']}/time")),
                'time.read_all' => $this->get(Api::url($ws, "time-entries/export?project={$project['id']}")),
                'time.take_over' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/timer/take-over"), [], Api::key()),
                'time.export_scoped' => $this->get(Api::url($ws, "time-entries/export?scope=task&task={$other['id']}")),
                'template.apply_task' => (function () use ($ws, $other, $project, $sections) {
                    $template = $this->postJson(Api::url($ws, "tasks/{$other['id']}/templates"), ['name' => 'T', 'scope' => 'personal'], Api::key())->assertCreated()->json('data.id');

                    return $this->postJson(Api::url($ws, "projects/{$project['id']}/apply-template"), ['template_id' => $template, 'section_id' => $sections[0]['id']], Api::key());
                })(),
                'template.save_task' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/templates"), ['name' => 'T', 'scope' => 'personal'], Api::key()),
                'template.save_project' => $this->postJson(Api::url($ws, "projects/{$project['id']}/templates"), ['name' => 'T', 'scope' => 'personal'], Api::key()),
                'template.save_task_project' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/templates"), ['name' => 'T', 'scope' => 'project', 'project_id' => $project['id']], Api::key()),
                'template.manage_project_other' => (function () use ($ws, $t, $other, $project) {
                    $this->actingAs(Api::user($t['member2']));
                    $id = $this->postJson(Api::url($ws, "tasks/{$other['id']}/templates"), ['name' => 'Owner\'s', 'scope' => 'project', 'project_id' => $project['id']], Api::key())->assertCreated()->json('data.id');
                    $this->actingAs(Api::user($t['member']));

                    return $this->patchJson(Api::url($ws, "project-templates/{$id}"), ['name' => 'Renamed']);
                })(),
                'project.duplicate' => $this->postJson(Api::url($ws, "projects/{$project['id']}/duplicate"), ['name' => 'Copy'], Api::key()),
                'project.export' => $this->postJson(Api::url($ws, "projects/{$project['id']}/exports"), ['format' => 'csv'], Api::key()),
                'claude_link.read' => $this->getJson(Api::url($ws, "projects/{$project['id']}/claude-link")),
                'claude_link.project' => $this->putJson(Api::url($ws, "projects/{$project['id']}/claude-link"), ['url' => 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10']),
                'claude_link.task' => $this->putJson(Api::url($ws, "tasks/{$other['id']}/claude-link"), ['url' => 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10', 'label' => 'Research']),
                'claude_link.unlink_other' => (function () use ($ws, $t, $other) {
                    $this->actingAs(Api::user($t['member2']));
                    $this->putJson(Api::url($ws, "tasks/{$other['id']}/claude-link"), ['url' => 'https://claude.ai/project/0b6f2c1e-8a4d-4f3b-9d1e-7c2a5b8e9f10'])->assertCreated();
                    $this->actingAs(Api::user($t['member']));

                    return $this->deleteJson(Api::url($ws, "tasks/{$other['id']}/claude-link"));
                })(),
                'crdt.read' => $this->getJson(Api::url($ws, "crdt/task_description/{$other['id']}")),
                'crdt.write' => $this->postJson(Api::url($ws, "crdt/task_description/{$other['id']}/updates"), ['epoch' => 1, 'client_update_id' => (string) Str::uuid(), 'update' => 'AQ==']),
                'task.copy_to_workspace' => $this->postJson(Api::url($ws, "tasks/{$other['id']}/copy-to-workspace"), ['workspace_id' => Tenancy::workspace('Elsewhere', [$t['member'] => 'owner'])['id']], Api::key()),
                'task.copy_into_project' => (function () use ($ws, $t, $project) {
                    $source = Tenancy::workspace('Elsewhere', [$t['member'] => 'owner']);
                    $task = $this->postJson(Api::url($source, 'tasks'), ['title' => 'Mine elsewhere'], Api::key())->assertCreated()->json('data.id');

                    return $this->postJson(Api::url($source, "tasks/{$task}/copy-to-workspace"), ['workspace_id' => $ws['id'], 'project_id' => $project['id']], Api::key());
                })(),
                'post.create' => $this->postJson(Api::url($ws, "projects/{$project['id']}/posts"), ['body' => rmWords()], Api::key()),
                'post.read' => $this->getJson(Api::url($ws, "projects/{$project['id']}/posts")),
                'post.edit_own' => (function () use ($ws, $project) {
                    $post = $this->postJson(Api::url($ws, "projects/{$project['id']}/posts"), ['body' => rmWords()], Api::key());

                    return $post->isSuccessful() ? $this->patchJson(Api::url($ws, 'posts/'.$post->json('data.id')), ['body' => rmWords('Edited')], Api::ifMatch(1)) : $post;
                })(),
                'post.edit_other' => $this->patchJson(Api::url($ws, 'posts/'.rmOthersPost($this, $t, $ws, $project['id'])), ['body' => rmWords('Edited')], Api::ifMatch(1)),
                'post.delete_other' => $this->deleteJson(Api::url($ws, 'posts/'.rmOthersPost($this, $t, $ws, $project['id']))),
                'post.pin' => $this->putJson(Api::url($ws, 'posts/'.rmOthersPost($this, $t, $ws, $project['id']).'/pin')),
                'post.react' => $this->putJson(Api::url($ws, 'posts/'.rmOthersPost($this, $t, $ws, $project['id']).'/reactions'), ['emoji' => '👍']),
                'post.reply' => $this->postJson(Api::url($ws, 'posts/'.rmOthersPost($this, $t, $ws, $project['id']).'/replies'), ['body' => rmWords()], Api::key()),
                'post.attach_own' => (function () use ($ws, $project) {
                    $post = $this->postJson(Api::url($ws, "projects/{$project['id']}/posts"), ['body' => rmWords()], Api::key());

                    return $post->isSuccessful() ? $this->postJson(Api::url($ws, 'posts/'.$post->json('data.id').'/files'), ['name' => 'a.txt', 'mime' => 'text/plain', 'bytes' => 3], Api::key()) : $post;
                })(),
                'post.attach_other' => $this->postJson(Api::url($ws, 'posts/'.rmOthersPost($this, $t, $ws, $project['id']).'/files'), ['name' => 'a.txt', 'mime' => 'text/plain', 'bytes' => 3], Api::key()),
                'post.file_remove_other' => $this->deleteJson(Api::url($ws, 'files/'.rmPostFile($t, $ws, rmOthersPost($this, $t, $ws, $project['id'])))),
                'post.file_download' => (function () use ($ws, $t, $project) {
                    app()->instance(FileStorage::class, $storage = new FakeFileStorage);
                    $post = rmOthersPost($this, $t, $ws, $project['id']);
                    $file = rmPostFile($t, $ws, $post);
                    $storage->put("{$ws['id']}/posts/{$post}/{$file}/final", 'ten bytes!', 'application/pdf');

                    return $this->getJson(Api::url($ws, "files/{$file}/download"));
                })(),
                'doc.duplicate' => $this->postJson(Api::url($ws, 'docs/'.rmOthersDoc($this, $t, $ws, $project['id']).'/duplicate'), ['title' => 'Copy'], Api::key()),
                'doc.move' => $this->postJson(Api::url($ws, 'docs/'.rmOthersDoc($this, $t, $ws, $project['id']).'/move'), ['parent_id' => null, 'position' => 0], Api::ifMatch(1)),
                'doc.read' => $this->getJson(Api::url($ws, 'docs/'.rmOthersDoc($this, $t, $ws, $project['id']))),
                'doc.create' => $this->postJson(Api::url($ws, "projects/{$project['id']}/docs"), ['title' => 'Page'], Api::key()),
                'doc.edit' => $this->patchJson(Api::url($ws, 'docs/'.rmOthersDoc($this, $t, $ws, $project['id'])), ['body' => rmWords('Edited')], Api::ifMatch(1)),
                'doc.delete' => $this->deleteJson(Api::url($ws, 'docs/'.rmOthersDoc($this, $t, $ws, $project['id']))),
                'doc.restore' => (function () use ($ws, $t, $project) {
                    $doc = rmOthersDoc($this, $t, $ws, $project['id']);
                    $this->actingAs(Api::user($t['member2']));
                    $this->patchJson(Api::url($ws, "docs/{$doc}"), ['body' => rmWords('Second')], Api::ifMatch(1))->assertOk();
                    $first = collect($this->getJson(Api::url($ws, "docs/{$doc}/versions"))->json('data'))->firstWhere('version', 1)['id'];
                    $this->actingAs(Api::user($t['member']));

                    return $this->postJson(Api::url($ws, "docs/{$doc}/versions/{$first}/restore"), [], Api::ifMatch(2));
                })(),
                'doc.trash' => $this->getJson(Api::url($ws, "projects/{$project['id']}/docs/trash")),
                'doc.untrash' => (function () use ($ws, $t, $project) {
                    $doc = rmOthersDoc($this, $t, $ws, $project['id']);
                    $this->actingAs(Api::user($t['member2']));
                    $this->deleteJson(Api::url($ws, "docs/{$doc}"))->assertOk();
                    $this->actingAs(Api::user($t['member']));

                    return $this->postJson(Api::url($ws, "docs/{$doc}/restore"));
                })(),
                'doc.from_template' => $this->postJson(Api::url($ws, "projects/{$project['id']}/docs"), ['title' => 'Retro', 'template' => 'starter:retro'], Api::key()),
                'doc.save_template_project' => $this->postJson(Api::url($ws, 'docs/'.rmOthersDoc($this, $t, $ws, $project['id']).'/templates'), ['name' => 'Kickoff', 'scope' => 'project'], Api::key()),
                'doc.attach' => $this->postJson(Api::url($ws, 'docs/'.rmOthersDoc($this, $t, $ws, $project['id']).'/files'), ['name' => 'a.png', 'mime' => 'image/png', 'bytes' => 3], Api::key()),
                'doc.file_remove' => $this->deleteJson(Api::url($ws, 'files/'.rmDocFile($t, $ws, rmOthersDoc($this, $t, $ws, $project['id'])))),
                'doc.file_states' => (function () use ($ws, $t, $project) {
                    $doc = rmOthersDoc($this, $t, $ws, $project['id']);

                    return $this->getJson(Api::url($ws, "docs/{$doc}/files?ids=".rmDocFile($t, $ws, $doc)));
                })(),
                'doc.file_download' => (function () use ($ws, $t, $project) {
                    app()->instance(FileStorage::class, $storage = new FakeFileStorage);
                    $doc = rmOthersDoc($this, $t, $ws, $project['id']);
                    $file = rmDocFile($t, $ws, $doc);
                    $storage->put("{$ws['id']}/docs/{$doc}/{$file}/final", 'ten bytes!', 'application/pdf');

                    return $this->getJson(Api::url($ws, "files/{$file}/download"));
                })(),
                'form.manage' => $this->postJson(Api::url($ws, "projects/{$project['id']}/forms"), ['name' => 'Intake'], Api::key()),
                'form.read' => $this->getJson(Api::url($ws, "projects/{$project['id']}/forms")),
                'form.duplicate' => (function () use ($ws, $t, $project) {
                    $this->actingAs(Api::user($t['owner']));
                    $form = $this->postJson(Api::url($ws, "projects/{$project['id']}/forms"), ['name' => 'Intake'], Api::key())->assertCreated()->json('data.id');
                    $this->actingAs(Api::user($t['member']));

                    return $this->postJson(Api::url($ws, "forms/{$form}/duplicate"), ['name' => 'Copy of Intake'], Api::key());
                })(),
                // A private project has no public link at all: these three use a workspace-visible one.
                'board_link.create' => $this->postJson(Api::url($ws, 'projects/'.rmOpenProject($this, $t, $ws, $projectRole).'/public-link'), [], Api::key()),
                'board_link.read' => $this->getJson(Api::url($ws, 'projects/'.rmOpenProject($this, $t, $ws, $projectRole).'/public-link')),
                'board_link.manage' => (function () use ($ws, $t, $projectRole) {
                    $open = rmOpenProject($this, $t, $ws, $projectRole);
                    $this->actingAs(Api::user($t['owner']));
                    $this->postJson(Api::url($ws, "projects/{$open}/public-link"), [], Api::key())->assertSuccessful();
                    $this->actingAs(Api::user($t['member']));

                    return $this->postJson(Api::url($ws, "projects/{$open}/public-link/regenerate"), [], Api::key());
                })(),
                'board_link.update' => (function () use ($ws, $t, $projectRole) {
                    $open = rmOpenProject($this, $t, $ws, $projectRole);
                    $this->actingAs(Api::user($t['owner']));
                    $this->postJson(Api::url($ws, "projects/{$open}/public-link"), [], Api::key())->assertSuccessful();
                    $this->actingAs(Api::user($t['member']));

                    return $this->patchJson(Api::url($ws, "projects/{$open}/public-link"), ['show_assignees' => true], Api::ifMatch(1));
                })(),
                'board_link.disable' => (function () use ($ws, $t, $projectRole) {
                    $open = rmOpenProject($this, $t, $ws, $projectRole);
                    $this->actingAs(Api::user($t['owner']));
                    $this->postJson(Api::url($ws, "projects/{$open}/public-link"), [], Api::key())->assertSuccessful();
                    $this->actingAs(Api::user($t['member']));

                    return $this->deleteJson(Api::url($ws, "projects/{$open}/public-link"));
                })(),
                'automation.read' => $this->getJson(Api::url($ws, "projects/{$project['id']}/automations")),
                'automation.runs' => $this->getJson(Api::url($ws, "projects/{$project['id']}/automations/runs")),
                'automation.manage' => $this->postJson(Api::url($ws, "projects/{$project['id']}/automations"), ['name' => 'R', 'trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'complete']]], Api::key()),
                'automation.edit' => $this->patchJson(Api::url($ws, 'automations/'.rmRule($this, $t, $ws, $project['id'])), ['name' => 'R2'], Api::ifMatch(1)),
                'automation.delete' => $this->deleteJson(Api::url($ws, 'automations/'.rmRule($this, $t, $ws, $project['id']))),
                'pin.read' => $this->getJson(Api::url($ws, 'files/'.rmCleanImage($t, $ws, $other['id']).'/pins')),
                'pin.create' => $this->postJson(Api::url($ws, 'files/'.rmCleanImage($t, $ws, $other['id']).'/pins'), ['x' => 0.5, 'y' => 0.5, 'body' => rmWords()], Api::key()),
                'pin.reply' => $this->postJson(Api::url($ws, 'pins/'.rmOthersPin($this, $t, $ws, $other['id']).'/comments'), ['body' => rmWords()], Api::key()),
                'pin.resolve_other' => $this->putJson(Api::url($ws, 'pins/'.rmOthersPin($this, $t, $ws, $other['id']).'/resolve')),
                'pin.kind_other' => $this->putJson(Api::url($ws, 'pins/'.rmOthersPin($this, $t, $ws, $other['id']).'/kind'), ['kind' => 'changes']),
                'pin.subtask' => $this->postJson(Api::url($ws, 'pins/'.rmOthersPin($this, $t, $ws, $other['id']).'/subtask')),
                'pin.delete_other' => $this->deleteJson(Api::url($ws, 'pins/'.rmOthersPin($this, $t, $ws, $other['id']))),
                'ai.breakdown', 'ai.summary' => (function () use ($ws, $t, $other, $action) {
                    $summary = $action === 'ai.summary';
                    $ai = new FakeClaudeAssistant;
                    $ai->willPlan($summary ? [['name' => 'propose_summary', 'input' => ['bullets' => ['Fine']]]] : [['name' => 'add_subtasks', 'input' => ['subtasks' => [['title' => 'Step']]]]]);
                    app()->instance(ClaudeAssistant::class, $ai);
                    $this->actingAs(Api::user($t['owner']))->patchJson(Api::url($ws, 'workspace-integrations/ai'), ['enabled' => true])->assertOk();
                    RateLimiter::clear('ai:workspace:'.$ws['id']);
                    RateLimiter::clear('ai:user:'.$t['member']);

                    return $this->actingAs(Api::user($t['member']))->postJson(Api::url($ws, "assistant/tasks/{$other['id']}/".($summary ? 'summary' : 'breakdown')), [], Api::key());
                })(),
                'view.read_shared' => $this->getJson(Api::url($ws, 'saved-views/'.rmSharedView($this, $t, $ws, $project['id']))),
                'view.save_personal' => $this->postJson(Api::url($ws, "projects/{$project['id']}/saved-views"), ['name' => 'Mine', 'view_type' => 'list', 'config' => ['group' => 'due'], 'shared' => false], Api::key()),
                'view.save_shared' => $this->postJson(Api::url($ws, "projects/{$project['id']}/saved-views"), ['name' => 'Ours', 'view_type' => 'board', 'config' => [], 'shared' => true], Api::key()),
                'view.update_shared' => $this->patchJson(Api::url($ws, 'saved-views/'.rmSharedView($this, $t, $ws, $project['id'])), ['config' => ['group' => 'due']], Api::ifMatch(1)),
                'view.delete_shared' => $this->deleteJson(Api::url($ws, 'saved-views/'.rmSharedView($this, $t, $ws, $project['id']))),
                'view.update_personal' => $this->patchJson(Api::url($ws, 'saved-views/'.rmPersonalView($t, $ws, $project['id'])), ['name' => 'Renamed'], Api::ifMatch(1)),
                'view.delete_personal' => $this->deleteJson(Api::url($ws, 'saved-views/'.rmPersonalView($t, $ws, $project['id']))),
            };

            // Visible either way: a refusal is 403, never 404.
            expect($response->status())->toBe($expected[$projectRole] ? $response->status() : 403)
                ->and($response->isSuccessful())->toBe($expected[$projectRole]);
        });
    }
}

/** M7.8: a rule made by the project's owner (member2); the caller acts as member again. */
function rmRule(object $test, array $t, array $ws, string $projectId): string
{
    $test->actingAs(Api::user($t['member2']));
    $id = (string) $test->postJson(Api::url($ws, "projects/{$projectId}/automations"), ['name' => 'R', 'trigger' => ['type' => 'task.created'], 'actions' => [['type' => 'complete']]], Api::key())->assertCreated()->json('data.id');
    $test->actingAs(Api::user($t['member']));

    return $id;
}

/** @return array<string, mixed> a one-paragraph Tiptap document */
function rmWords(string $text = 'Hi'): array
{
    return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
}

/** M6.6: a post by the project's owner (member2); the caller acts as member again. */
function rmOthersPost(object $test, array $t, array $ws, string $projectId): string
{
    $test->actingAs(Api::user($t['member2']));
    $id = $test->postJson(Api::url($ws, "projects/{$projectId}/posts"), ['body' => rmWords()], Api::key())->assertCreated()->json('data.id');
    $test->actingAs(Api::user($t['member']));

    return $id;
}

/** M7.9: a workspace-visible project by member2 with member in $role; the caller acts as member again. */
function rmOpenProject(object $test, array $t, array $ws, string $role): string
{
    $test->actingAs(Api::user($t['member2']));
    $id = (string) $test->postJson(Api::url($ws, 'projects'), ['name' => 'Open roles', 'template' => 'kanban'], Api::key())->assertCreated()->json('data.id');
    Api::addToProject($ws, $t['owner'], $id, $t['member'], $role);
    $test->actingAs(Api::user($t['member']));

    return $id;
}

/** M6.6: a page by the project's owner (member2); the caller acts as member again. */
function rmOthersDoc(object $test, array $t, array $ws, string $projectId): string
{
    $test->actingAs(Api::user($t['member2']));
    $id = $test->postJson(Api::url($ws, "projects/{$projectId}/docs"), ['title' => 'Owner page'], Api::key())->assertCreated()->json('data.id');
    $test->actingAs(Api::user($t['member']));

    return $id;
}

/** M6.6 E4: a clean image (with its preview) on the task — written as the scan would leave it. */
function rmCleanImage(array $t, array $ws, string $taskId): string
{
    $id = (string) Str::ulid();
    Api::inScope($ws, $t['owner'], fn () => DB::table('files')->insert([
        'id' => $id, 'workspace_id' => $ws['id'], 'task_id' => $taskId, 'uploaded_by' => $t['member2'], 'name' => 'hero.png', 'mime' => 'image/png', 'bytes' => 10,
        'storage_key' => "{$ws['id']}/{$taskId}/{$id}/final", 'upload_status' => 'complete', 'scan_status' => 'clean', 'thumbnail_key' => "{$ws['id']}/{$taskId}/{$id}/final.thumb.jpg",
        'created_at' => now(), 'updated_at' => now(),
    ]));

    return $id;
}

/** M6.10: a clean file on a post by the project's owner (member2). */
function rmPostFile(array $t, array $ws, string $postId): string
{
    $id = (string) Str::ulid();
    Api::inScope($ws, $t['owner'], fn () => DB::table('files')->insert([
        'id' => $id, 'workspace_id' => $ws['id'], 'task_id' => null, 'post_id' => $postId, 'uploaded_by' => $t['member2'], 'name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 10,
        'storage_key' => "{$ws['id']}/posts/{$postId}/{$id}/final", 'upload_status' => 'complete', 'scan_status' => 'clean', 'created_at' => now(), 'updated_at' => now(),
    ]));

    return $id;
}

/** M7.2 (c): a clean file on a doc page, uploaded by the project's owner (member2). */
function rmDocFile(array $t, array $ws, string $docId): string
{
    $id = (string) Str::ulid();
    Api::inScope($ws, $t['owner'], fn () => DB::table('files')->insert([
        'id' => $id, 'workspace_id' => $ws['id'], 'task_id' => null, 'doc_id' => $docId, 'uploaded_by' => $t['member2'], 'name' => 'brief.pdf', 'mime' => 'application/pdf', 'bytes' => 10,
        'storage_key' => "{$ws['id']}/docs/{$docId}/{$id}/final", 'upload_status' => 'complete', 'scan_status' => 'clean', 'created_at' => now(), 'updated_at' => now(),
    ]));

    return $id;
}

/** M6.6 E4: a pin by the project's owner (member2) on a clean image; the caller acts as member again. */
function rmOthersPin(object $test, array $t, array $ws, string $taskId): string
{
    $test->actingAs(Api::user($t['member2']));
    $id = $test->postJson(Api::url($ws, 'files/'.rmCleanImage($t, $ws, $taskId).'/pins'), ['x' => 0.5, 'y' => 0.5, 'body' => rmWords()], Api::key())->assertCreated()->json('data.id');
    $test->actingAs(Api::user($t['member']));

    return $id;
}

/** M7.3: a shared saved view by the project's owner (member2); the caller acts as member again. */
function rmSharedView(object $test, array $t, array $ws, string $projectId): string
{
    $test->actingAs(Api::user($t['member2']));
    $id = $test->postJson(Api::url($ws, "projects/{$projectId}/saved-views"), ['name' => 'Sprint board', 'view_type' => 'board', 'config' => ['filter' => ['mine' => true]], 'shared' => true], Api::key())->assertCreated()->json('data.id');
    $test->actingAs(Api::user($t['member']));

    return $id;
}

/** M7.3: a personal view of the member under test (written as it is stored, whatever their role now). */
function rmPersonalView(array $t, array $ws, string $projectId): string
{
    $id = (string) Str::ulid();
    Api::inScope($ws, $t['owner'], fn () => DB::table('saved_views')->insert([
        'id' => $id, 'workspace_id' => $ws['id'], 'project_id' => $projectId, 'owner_sub' => $t['member'], 'name' => 'Mine', 'view_type' => 'list',
        'config' => '{}', 'shared' => false, 'position' => 'a0', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]));

    return $id;
}
