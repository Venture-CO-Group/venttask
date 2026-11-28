<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M5.3 (spec 12, Figma 119:8795–119:9133): a workspace with its language, the welcome steps, a first
 * project with three tasks that teach, a waiting invitation first, and the "invite your team" note.
 */
it('creates the workspace in the chosen language and continues with the welcome steps', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub, 'hu');
    $this->actingAs(UserProfile::query()->findOrFail($sub));
    $response = $this->post('/workspaces', ['name' => 'Venture Co Group', 'locale' => 'de']);
    $ws = collect($this->getJson('/me/workspaces')->json('workspaces'))->firstWhere('name', 'Venture Co Group');
    $slug = $ws['slug'];
    $response->assertRedirect("/w/{$slug}/welcome");
    expect(Api::inScope($ws, $sub, fn () => DB::table('workspaces')->where('slug', $slug)->value('default_locale')))->toBe('de');
    $this->get("/w/{$slug}/welcome")->assertOk()->assertInertia(fn ($p) => $p->component('Onboarding/Welcome'));
    $this->post('/workspaces', ['name' => 'Another', 'locale' => 'xx'])->assertSessionHasErrors('locale');
});

it('shows a waiting invitation first on the create page', function () {
    $t = Api::team();
    $newcomer = Tenancy::sub();
    Tenancy::profile($newcomer);
    $this->actingAs(Api::user($t['owner']));
    $this->postJson(Api::url($t['ws'], 'invitations'), ['emails' => [$newcomer.'@example.test'], 'role' => 'member'], Api::key())->assertCreated();
    $this->actingAs(UserProfile::query()->findOrFail($newcomer));
    $this->get('/workspaces/new')->assertOk()->assertInertia(fn ($p) => $p->component('Workspace/Create')
        ->where('invitations.0.workspace', 'Alpha')->where('workspaceLanguage', 'en'));
});

it('starts a first project with three tasks that teach, in the creator\'s language, at the top of the first column', function () {
    $t = Api::team('Alpha', 'hu');
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => 'Első', 'template' => 'kanban', 'tutorial' => true], Api::key())->assertCreated()->json('data');
    $board = $this->getJson(Api::url($t['ws'], "projects/{$project['id']}/tasks"))->json();
    $first = $board['sections'][0]['id'];
    $titles = collect($board['data'])->where('section_id', $first)->pluck('title')->values()->all();
    expect(array_slice($titles, 0, 3))->toBe(['Pipálj ki — kattints a bal oldali körre', 'Húzz át egy másik oszlopba (vagy nyiss meg, és válaszd az „Áthelyezés ide” pontot)', 'Nyomd meg a Q-t, és vegyél fel egy saját taskot'])
        ->and(count($titles))->toBe(5); // and the template's own two

    $blank = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => 'Üres', 'template' => 'blank', 'tutorial' => true], Api::key())->json('data');
    expect($this->getJson(Api::url($t['ws'], "projects/{$blank['id']}/tasks"))->json('data'))->toHaveCount(3);
});

it('keeps the welcome steps for owners and admins, and tells My Day when one is alone', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['member']));
    $this->get("/w/{$t['ws']['slug']}/welcome")->assertNotFound();
    $this->actingAs(Api::user($t['owner']));
    $this->get("/w/{$t['ws']['slug']}")->assertInertia(fn ($p) => $p->where('alone', false));

    $solo = Tenancy::sub();
    Tenancy::profile($solo);
    $ws = Tenancy::workspace('Solo', [$solo => 'owner']);
    $this->actingAs(UserProfile::query()->findOrFail($solo));
    $this->get("/w/{$ws['slug']}")->assertInertia(fn ($p) => $p->where('alone', true));
});
