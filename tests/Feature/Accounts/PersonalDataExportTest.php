<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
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
    $this->get("/w/{$t['ws']['slug']}/settings/account")->assertOk()
        ->assertInertia(fn ($p) => $p->component('Settings/Account')->where('ssoPrivacyUrl', config('services.ventsso.base_url').'/account/privacy'));
});
