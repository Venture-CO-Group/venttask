<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.1 N3, N4, U6 (spec 23.1, Figma 136:17418 + dev notes): favourites per person, folders per
 * workspace (owners and admins manage them; a private project inside one is still shown only to
 * the entitled — rule 2), per-person order and collapsed folders, project icons (emoji too).
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->ws = $this->t['ws'];
    $this->actingAs(Api::user($this->t['owner']));
    $this->open = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Open'], Api::key())->assertCreated()->json('data');
    $this->other = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Other'], Api::key())->assertCreated()->json('data');
    // member2's private project: nobody else was added.
    $this->actingAs(Api::user($this->t['member2']));
    $this->private = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Secret plan', 'visibility' => 'private'], Api::key())->assertCreated()->json('data');
});

function sidebarAs(object $test, string $sub): array
{
    $test->actingAs(Api::user($sub));

    return $test->getJson(Api::url($test->ws, 'sidebar'))->assertOk()->json('data');
}

describe('favourites (N3)', function () {
    it('stars and unstars a project for me only, in my own order', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "favorites/{$this->open['id']}"))->assertNoContent();
        $this->putJson(Api::url($this->ws, "favorites/{$this->other['id']}"))->assertNoContent();
        $this->putJson(Api::url($this->ws, "favorites/{$this->open['id']}"))->assertNoContent(); // idempotent

        expect(sidebarAs($this, $this->t['member'])['favorites'])->toBe([$this->open['id'], $this->other['id']]);

        $this->putJson(Api::url($this->ws, 'favorites'), ['order' => [$this->other['id'], $this->open['id']]])->assertNoContent();
        expect(sidebarAs($this, $this->t['member'])['favorites'])->toBe([$this->other['id'], $this->open['id']])
            ->and(sidebarAs($this, $this->t['admin'])['favorites'])->toBe([]);

        $this->actingAs(Api::user($this->t['member']));
        $this->deleteJson(Api::url($this->ws, "favorites/{$this->other['id']}"))->assertNoContent();
        expect(sidebarAs($this, $this->t['member'])['favorites'])->toBe([$this->open['id']]);
    });

    it('cannot star a project I may not see (404, rule 2)', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "favorites/{$this->private['id']}"))->assertNotFound();
        $this->actingAs(Api::user($this->t['guest']));
        $this->putJson(Api::url($this->ws, "favorites/{$this->open['id']}"))->assertNotFound();
    });

    it('drops a favourite from the list once the project is no longer visible to me', function () {
        Api::addToProject($this->ws, $this->t['owner'], $this->private['id'], $this->t['member'], 'viewer');
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "favorites/{$this->private['id']}"))->assertNoContent();
        Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('project_members')->where('project_id', $this->private['id'])->where('sub', $this->t['member'])->delete());

        $sidebar = sidebarAs($this, $this->t['member']);
        expect($sidebar['favorites'])->toBe([])
            ->and(json_encode($sidebar))->not->toContain('Secret plan');
    });

    it('ignores ids in the order that are not my favourites', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->putJson(Api::url($this->ws, "favorites/{$this->open['id']}"))->assertNoContent();
        $this->putJson(Api::url($this->ws, 'favorites'), ['order' => [$this->private['id'], $this->open['id']]])->assertNoContent();
        expect(sidebarAs($this, $this->t['member'])['favorites'])->toBe([$this->open['id']]);
        $this->putJson(Api::url($this->ws, 'favorites'), ['order' => ['not-a-ulid']])->assertUnprocessable();
    });
});

describe('folders (N4)', function () {
    it('lets owners and admins create, rename and delete folders; members and guests are refused', function () {
        foreach (['owner', 'admin'] as $role) {
            $this->actingAs(Api::user($this->t[$role]));
            $folder = $this->postJson(Api::url($this->ws, 'folders'), ['name' => "Clients {$role}"], Api::key())->assertCreated()->json('data');
            $this->patchJson(Api::url($this->ws, "folders/{$folder['id']}"), ['name' => "Renamed {$role}"])->assertOk()->assertJsonPath('data.name', "Renamed {$role}");
        }
        foreach (['member', 'guest'] as $role) {
            $this->actingAs(Api::user($this->t[$role]));
            $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Mine'], Api::key())->assertForbidden();
        }
    });

    it('validates a folder name: 1–80 characters on /v1 (the Figma\'s 60 is the dialog\'s limit — closing review I3)', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => ''], Api::key())->assertUnprocessable();
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => '   '], Api::key())->assertUnprocessable();
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => str_repeat('x', 81)], Api::key())->assertUnprocessable();
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => str_repeat('é', 60)], Api::key())->assertCreated();
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => str_repeat('x', 80)], Api::key())->assertCreated();
    });

    it('keeps folder names unique per workspace (case and spaces aside), on create and rename', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $clients = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Clients'], Api::key())->assertCreated()->json('data');
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => '  clients '], Api::key())->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'errors.folder_name_taken');
        $intern = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Internal'], Api::key())->assertCreated()->json('data');
        $this->patchJson(Api::url($this->ws, "folders/{$intern['id']}"), ['name' => 'CLIENTS'])->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'errors.folder_name_taken');
        // Its own name (another case) is not a clash; another workspace's folder neither.
        $this->patchJson(Api::url($this->ws, "folders/{$clients['id']}"), ['name' => 'CLIENTS'])->assertOk()->assertJsonPath('data.name', 'CLIENTS');
        $other = Tenancy::workspace('Other', [$this->t['owner'] => 'owner']);
        $this->postJson(Api::url($other, 'folders'), ['name' => 'Clients'], Api::key())->assertCreated();
        // A deleted folder frees its name.
        $this->deleteJson(Api::url($this->ws, "folders/{$intern['id']}"))->assertOk();
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Internal'], Api::key())->assertCreated();
    });

    it('shows a private project inside a folder only to the entitled, and hides a folder that is empty for me', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $clients = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Clients'], Api::key())->json('data');
        $hidden = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Hidden only'], Api::key())->json('data');
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['folder_id' => $clients['id']], Api::ifMatch($this->open['version']))->assertOk()->assertJsonPath('data.folder_id', $clients['id']);
        $private = $this->getJson(Api::url($this->ws, "projects/{$this->private['id']}"))->json('data');
        $this->patchJson(Api::url($this->ws, "projects/{$this->private['id']}"), ['folder_id' => $clients['id']], Api::ifMatch($private['version']))->assertOk();
        $other = $this->getJson(Api::url($this->ws, "projects/{$this->other['id']}"))->json('data');
        $this->patchJson(Api::url($this->ws, "projects/{$this->other['id']}"), ['folder_id' => $hidden['id']], Api::ifMatch($other['version']))->assertOk();
        Api::addToProject($this->ws, $this->t['owner'], $this->other['id'], $this->t['guest'], 'viewer');
        // "Hidden only" now holds a workspace project the guest sees … and nothing a member cannot see.

        $member = sidebarAs($this, $this->t['member']);
        expect(array_column($member['folders'], 'name'))->toBe(['Clients', 'Hidden only'])
            ->and(array_column($member['projects'], 'name'))->not->toContain('Secret plan')
            ->and(json_encode($member))->not->toContain('Secret plan');

        $guest = sidebarAs($this, $this->t['guest']);
        expect(array_column($guest['folders'], 'name'))->toBe(['Hidden only'])
            ->and(array_column($guest['projects'], 'name'))->toBe(['Other']);

        $owner = sidebarAs($this, $this->t['owner']);
        expect(array_column($owner['projects'], 'folder_id', 'name'))->toMatchArray(['Secret plan' => $clients['id'], 'Open' => $clients['id']])
            ->and($owner['can_manage_folders'])->toBeTrue()
            ->and($member['can_manage_folders'])->toBeFalse();

        // An owner sees an empty folder (to fill it); a member does not.
        $this->actingAs(Api::user($this->t['owner']));
        $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Empty'], Api::key())->assertCreated();
        expect(array_column(sidebarAs($this, $this->t['owner'])['folders'], 'name'))->toContain('Empty')
            ->and(array_column(sidebarAs($this, $this->t['member'])['folders'], 'name'))->not->toContain('Empty');
    });

    it('answers 404, not 403, to a member for a folder that is empty for them', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $folder = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Board only'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['member']));
        $this->patchJson(Api::url($this->ws, "folders/{$folder['id']}"), ['name' => 'x'])->assertNotFound();
        $this->deleteJson(Api::url($this->ws, "folders/{$folder['id']}"))->assertNotFound();
    });

    it('moves a project into a folder only for owners and admins, and only into a folder of this workspace', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $folder = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Clients'], Api::key())->json('data');

        // member2 is the private project's admin, but folders are the workspace's.
        $this->actingAs(Api::user($this->t['member2']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->private['id']}"), ['folder_id' => $folder['id']], Api::ifMatch($this->private['version']))->assertForbidden();

        $this->actingAs(Api::user($this->t['admin']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['folder_id' => '01JAAAAAAAAAAAAAAAAAAAAAAA'], Api::ifMatch($this->open['version']))->assertUnprocessable();

        $foreign = Api::team('Bravo');
        $this->actingAs(Api::user($foreign['owner']));
        $theirs = $this->postJson(Api::url($foreign['ws'], 'folders'), ['name' => 'Theirs'], Api::key())->json('data');
        $this->actingAs(Api::user($this->t['admin']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['folder_id' => $theirs['id']], Api::ifMatch($this->open['version']))->assertUnprocessable();

        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['folder_id' => $folder['id']], Api::ifMatch($this->open['version']))->assertOk();
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['folder_id' => null], Api::ifMatch($this->open['version'] + 1))->assertOk()->assertJsonPath('data.folder_id', null);
    });

    it('deletes a folder undoably: its projects leave it and come back with the undo', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $folder = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Clients'], Api::key())->json('data');
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['folder_id' => $folder['id']], Api::ifMatch($this->open['version']))->assertOk();

        $undo = $this->deleteJson(Api::url($this->ws, "folders/{$folder['id']}"))->assertOk()->json('undo_token');
        $after = sidebarAs($this, $this->t['owner']);
        expect($after['folders'])->toBe([])
            ->and(collect($after['projects'])->firstWhere('id', $this->open['id'])['folder_id'])->toBeNull();

        $this->postJson("/api/v1/undo/{$undo}")->assertSuccessful();
        $back = sidebarAs($this, $this->t['owner']);
        expect(array_column($back['folders'], 'id'))->toBe([$folder['id']])
            ->and(collect($back['projects'])->firstWhere('id', $this->open['id'])['folder_id'])->toBe($folder['id']);
    });

    it('audits folder changes', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $folder = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'Clients'], Api::key())->json('data');
        $actions = Api::inScope($this->ws, $this->t['owner'], fn () => DB::table('audit_logs')->where('subject_id', $folder['id'])->pluck('action')->all());
        expect($actions)->toContain('folder.created');
    });
});

describe('order and collapsed folders, per person', function () {
    it('keeps my project and folder order and my collapsed folders, not anyone else\'s', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $a = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'A'], Api::key())->json('data');
        $b = $this->postJson(Api::url($this->ws, 'folders'), ['name' => 'B'], Api::key())->json('data');

        $prefs = ['project_order' => [$this->other['id'], $this->open['id']], 'folder_order' => [$b['id'], $a['id']], 'collapsed' => [$a['id']]];
        $this->putJson(Api::url($this->ws, 'sidebar/preferences'), $prefs)->assertOk();

        $mine = sidebarAs($this, $this->t['owner']);
        expect(array_column($mine['folders'], 'id'))->toBe([$b['id'], $a['id']])
            ->and(array_column($mine['projects'], 'id'))->toBe([$this->other['id'], $this->open['id'], $this->private['id']])
            ->and($mine['collapsed'])->toBe([$a['id']]);

        $admin = sidebarAs($this, $this->t['admin']);
        expect(array_column($admin['folders'], 'id'))->toBe([$a['id'], $b['id']])
            ->and($admin['collapsed'])->toBe([]);
    });

    it('refuses an oversized or malformed order', function () {
        $this->putJson(Api::url($this->ws, 'sidebar/preferences'), ['collapsed' => ['nope']])->assertUnprocessable();
        $this->putJson(Api::url($this->ws, 'sidebar/preferences'), ['project_order' => array_fill(0, 501, $this->open['id'])])->assertUnprocessable();
    });
});

describe('project icons (U6)', function () {
    it('takes an emoji or a glyph name as the icon, on create and in settings', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $rocket = $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'Launch', 'icon' => '🚀'], Api::key())->assertCreated()->assertJsonPath('data.icon', '🚀')->json('data');
        $this->patchJson(Api::url($this->ws, "projects/{$rocket['id']}"), ['icon' => '👩🏽‍💻'], Api::ifMatch($rocket['version']))->assertOk()->assertJsonPath('data.icon', '👩🏽‍💻');
        $this->patchJson(Api::url($this->ws, "projects/{$rocket['id']}"), ['icon' => 'layout'], Api::ifMatch($rocket['version'] + 1))->assertOk()->assertJsonPath('data.icon', 'layout');
        $this->patchJson(Api::url($this->ws, "projects/{$rocket['id']}"), ['icon' => null], Api::ifMatch($rocket['version'] + 2))->assertOk()->assertJsonPath('data.icon', null);
    });

    it('stores a project colour as one of the ten app tokens of the picker (Figma 152:25740); /v1 values map to the nearest (closing review I3)', function () {
        $this->actingAs(Api::user($this->t['owner']));
        foreach (['task', 'pay', 'sso', 'mail', 'sec', 'docs', 'post', 'studio', 'url', 'support'] as $color) {
            $this->postJson(Api::url($this->ws, 'projects'), ['name' => "C {$color}", 'color' => $color], Api::key())->assertCreated()->assertJsonPath('data.color', $color);
        }
        // The earlier /v1 shape ([a-z0-9-], up to 32) is still taken: other app hues to the nearest token, anything else to the default.
        foreach (['hub' => 'post', 'vault' => 'pay', 'pass' => 'pay', 'engh' => 'sso', 'sign' => 'studio', 'cookie' => 'support', 'os' => 'docs', 'red' => 'task', 'brand-1' => 'task'] as $old => $token) {
            $this->postJson(Api::url($this->ws, 'projects'), ['name' => "Old {$old}", 'color' => $old], Api::key())->assertCreated()->assertJsonPath('data.color', $token);
        }
        foreach (['#ff0000', 'var(--x)', 'TASK', str_repeat('a', 33)] as $color) {
            $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'X', 'color' => $color], Api::key())->assertUnprocessable();
        }
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['color' => 'studio', 'icon' => 'rocket'], Api::ifMatch($this->open['version']))->assertOk()
            ->assertJsonPath('data.color', 'studio')->assertJsonPath('data.icon', 'rocket');
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['color' => 'engh'], Api::ifMatch($this->open['version'] + 1))->assertOk()->assertJsonPath('data.color', 'sso');
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['color' => null], Api::ifMatch($this->open['version'] + 2))->assertOk()->assertJsonPath('data.color', null);
    });

    it('refuses text, markup or several emoji as an icon', function () {
        $this->actingAs(Api::user($this->t['owner']));
        foreach (['<b>x</b>', 'Hello world', '🚀🚀', 'A', '🚀x'] as $icon) {
            $this->postJson(Api::url($this->ws, 'projects'), ['name' => 'X', 'icon' => $icon], Api::key())->assertUnprocessable();
        }
    });

    it('lists the icon and the folder in the sidebar', function () {
        $this->actingAs(Api::user($this->t['owner']));
        $this->patchJson(Api::url($this->ws, "projects/{$this->open['id']}"), ['icon' => '✅'], Api::ifMatch($this->open['version']))->assertOk();
        expect(collect(sidebarAs($this, $this->t['member'])['projects'])->firstWhere('id', $this->open['id']))->toMatchArray(['icon' => '✅', 'folder_id' => null]);
    });
});

describe('archive from the sidebar', function () {
    it('archives undoably (project admins only)', function () {
        $this->actingAs(Api::user($this->t['member']));
        $this->postJson(Api::url($this->ws, "projects/{$this->open['id']}/archive"))->assertForbidden();

        $this->actingAs(Api::user($this->t['owner']));
        $res = $this->postJson(Api::url($this->ws, "projects/{$this->open['id']}/archive"))->assertOk()->assertJsonPath('data.archived', true);
        expect(array_column(sidebarAs($this, $this->t['owner'])['projects'], 'id'))->not->toContain($this->open['id']);

        $this->postJson('/api/v1/undo/'.$res->json('undo_token'))->assertSuccessful();
        expect(array_column(sidebarAs($this, $this->t['owner'])['projects'], 'id'))->toContain($this->open['id']);
    });
});

it('shares the same sidebar with every page of the workspace (the shell)', function () {
    $this->actingAs(Api::user($this->t['member']));
    $this->putJson(Api::url($this->ws, "favorites/{$this->open['id']}"))->assertNoContent();
    $this->get("/w/{$this->ws['slug']}")->assertOk()->assertInertia(fn ($page) => $page
        ->where('shell.sidebar.favorites', [$this->open['id']])
        ->where('shell.sidebar.can_manage_folders', false)
        ->has('shell.projects', 2)
        ->etc());
});
