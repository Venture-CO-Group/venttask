<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * spec 18 (H33): the right of access — one JSON file with everything ventTask holds about me:
 * profile, workspaces, my tasks and My Day, my comments, my notification settings and Inbox. Only
 * from workspaces I belong to; nothing of anyone else.
 */
it('downloads my data as one JSON file, from my workspaces only', function () {
    $t = Api::team();
    $other = Api::team('Elsewhere');
    $this->actingAs(Api::user($other['owner']));
    $this->postJson(Api::url($other['ws'], 'tasks'), ['title' => 'Not mine to see'], Api::key())->assertCreated();

    $this->actingAs(Api::user($t['member']));
    $task = $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Mine'], Api::key())->assertCreated()->json('data.id');
    $this->postJson(Api::url($t['ws'], "tasks/{$task}/comments"), ['body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'I said this']]]]]], Api::key())->assertCreated();

    $response = $this->get('/me/export')->assertOk();
    expect((string) $response->headers->get('Content-Disposition'))->toStartWith('attachment; filename="venttask-my-data-')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    $data = $response->json();
    expect($data['format'])->toBe('venttask-personal-data/1')
        ->and($data['profile']['id'])->toBe($t['member'])
        ->and(collect($data['workspaces'])->pluck('workspace')->all())->toBe(['Alpha'])
        ->and(collect($data['tasks']['items'])->pluck('title')->all())->toBe(['Mine'])
        ->and(collect($data['comments'])->pluck('text')->all())->toBe(['I said this'])
        ->and($data)->toHaveKey('notifications');
    expect(json_encode($data))->not->toContain('Not mine to see');
});

it('needs a signed-in person', function () {
    $this->getJson('/me/export')->assertUnauthorized();
});

it('shows My data in the settings, with the way to delete the account in ventSSO', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['guest']));
    // M6.1: My data is a tab of the settings modal; the old URL leads there.
    $this->get("/w/{$t['ws']['slug']}/settings/account")->assertRedirect("/w/{$t['ws']['slug']}/settings/my-data");
    $this->get("/w/{$t['ws']['slug']}/settings/my-data")->assertOk()
        ->assertInertia(fn ($p) => $p->component('Settings/Personal')->where('tab', 'my-data'));
    expect($this->getJson('/api/v1/me/profile')->json('data.sso.privacy'))->toStartWith(config('services.ventsso.base_url').'/account/privacy?return_to=');
});

it('lists a task of a private project I left by id only, never its current title (rule 2)', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => 'Board only', 'visibility' => 'private'], Api::key())->assertCreated()->json('data.id');
    Api::addToProject($t['ws'], $t['owner'], $project, $t['member'], 'editor');
    $this->actingAs(Api::user($t['member']));
    $task = $this->postJson(Api::url($t['ws'], 'tasks'), ['title' => 'Mine at first', 'project_id' => $project], Api::key())->assertCreated()->json('data.id');
    // They leave the project; someone renames the task.
    Api::inScope($t['ws'], $t['owner'], fn () => DB::table('project_members')->where('project_id', $project)->where('sub', $t['member'])->delete());
    Api::inScope($t['ws'], $t['owner'], fn () => DB::table('tasks')->where('id', $task)->update(['title' => 'Confidential new title']));

    $data = $this->get('/me/export')->assertOk()->json();
    $item = collect($data['tasks']['items'])->firstWhere('id', $task);
    expect($item)->toMatchArray(['title' => null, 'visible_to_you' => false, 'created_by_me' => true])
        ->and(json_encode($data))->not->toContain('Confidential new title');
});

it('includes the project status updates I wrote, as plain text — not other people\'s (final M6 review, S2)', function () {
    $t = Api::team();
    $this->actingAs(Api::user($t['owner']));
    $project = $this->postJson(Api::url($t['ws'], 'projects'), ['name' => 'Launch'], Api::key())->assertCreated()->json('data.id');
    Api::addToProject($t['ws'], $t['owner'], $project, $t['member'], 'admin'); // M6.10: only project admins post status updates
    $doc = fn (string $text): array => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    $this->postJson(Api::url($t['ws'], "projects/{$project}/status-updates"), ['status' => 'on_track', 'body' => $doc('Owner wrote this')], Api::key())->assertCreated();
    $this->actingAs(Api::user($t['member']));
    $mine = $this->postJson(Api::url($t['ws'], "projects/{$project}/status-updates"), ['status' => 'at_risk', 'body' => $doc('Vendor is late')], Api::key())->assertCreated()->json('data.id');

    $data = $this->get('/me/export')->assertOk()->json();

    expect($data['status_updates'])->toHaveCount(1)
        ->and($data['status_updates'][0])->toMatchArray(['id' => $mine, 'project_id' => $project, 'status' => 'at_risk', 'text' => 'Vendor is late'])
        ->and(json_encode($data))->not->toContain('Owner wrote this');
});
