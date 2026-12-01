<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.4 U7 (Figma 142:22586 + dev notes): the Pomodoro's lengths are the person's (Appearance), its
 * state survives a reload with the server's clock; it is always one's own (no sub in the URL).
 */
beforeEach(function () {
    $this->travelTo(new DateTimeImmutable('2026-11-30 14:45:00 UTC'));
    $this->t = Api::team();
    $this->actingAs(Api::user($this->t['member']));
});

it('keeps the Pomodoro lengths in the appearance settings, each within its range', function () {
    expect($this->patchJson('/api/v1/me/preferences', [])->assertOk()->json('data.pomodoro'))->toBe(['focus' => 25, 'short' => 5, 'long' => 15, 'rounds' => 4, 'log' => true, 'sound' => true, 'auto_start' => false]);
    $this->patchJson('/api/v1/me/preferences', ['pomodoro' => ['focus' => 50, 'short' => 10, 'long' => 20, 'rounds' => 3]])->assertOk()
        ->assertJsonPath('data.pomodoro.focus', 50);
    $this->patchJson('/api/v1/me/preferences', ['pomodoro' => ['focus' => 2, 'short' => 10, 'long' => 20, 'rounds' => 3]])->assertUnprocessable();
    $this->patchJson('/api/v1/me/preferences', ['pomodoro' => ['focus' => 25]])->assertUnprocessable();
    $this->get('/w/'.$this->t['ws']['slug'])->assertInertia(fn ($page) => $page->where('preferences.pomodoro.rounds', 3));
});

it('saves the state with the server\'s moment and gives it back after a reload; a null phase ends it', function () {
    $task = '01JAAAAAAAAAAAAAAAAAAAAAAA';
    $this->putJson('/api/v1/me/focus', ['phase' => 'focus', 'round' => 2, 'running' => true, 'left_seconds' => 1082, 'task_id' => $task])->assertOk()
        ->assertJsonPath('data', ['phase' => 'focus', 'round' => 2, 'running' => true, 'left_seconds' => 1082, 'at' => '2026-11-30T14:45:00Z', 'task_id' => $task, 'pinned' => []])
        ->assertJsonPath('now', '2026-11-30T14:45:00Z');
    $this->travel(5)->minutes();
    $this->getJson('/api/v1/me/focus')->assertOk()->assertJsonPath('data.left_seconds', 1082)->assertJsonPath('now', '2026-11-30T14:50:00Z');
    $this->putJson('/api/v1/me/focus', ['phase' => 'nap'])->assertUnprocessable();
    $this->putJson('/api/v1/me/focus', ['phase' => 'focus', 'left_seconds' => 99999])->assertUnprocessable();
    $this->putJson('/api/v1/me/focus', ['phase' => null])->assertOk()->assertJsonPath('data', null);
    // Someone else's is never reachable: there is no sub in the URL, and mine is empty for them.
    $this->actingAs(Api::user($this->t['member2']));
    $this->getJson('/api/v1/me/focus')->assertOk()->assertJsonPath('data', null);
});

it('opens focus mode as its own page of the workspace, with the state and the server\'s clock', function () {
    $this->putJson('/api/v1/me/focus', ['phase' => 'short', 'round' => 1, 'running' => true, 'left_seconds' => 300])->assertOk();
    $this->get('/w/'.$this->t['ws']['slug'].'/focus')->assertOk()->assertInertia(fn ($page) => $page->component('Focus')
        ->where('workspace.slug', $this->t['ws']['slug'])->where('session.phase', 'short')->where('now', '2026-11-30T14:45:00Z'));
    $beta = Api::team('Beta');
    $this->get('/w/'.$beta['ws']['slug'].'/focus')->assertNotFound();
});

it('keeps up to three tasks picked for the focus session (M6.10, Figma 155:26173)', function () {
    $a = '01JAAAAAAAAAAAAAAAAAAAAAAA';
    $b = '01JBBBBBBBBBBBBBBBBBBBBBBB';
    $this->putJson('/api/v1/me/focus', ['phase' => 'focus', 'pinned' => [$a, $b]])->assertOk()->assertJsonPath('data.pinned', [$a, $b]);
    // A later state without pins keeps them; four are too many; a null phase ends the session and its pins.
    $this->putJson('/api/v1/me/focus', ['phase' => 'focus', 'running' => true, 'left_seconds' => 60])->assertOk()->assertJsonPath('data.pinned', [$a, $b]);
    $this->putJson('/api/v1/me/focus', ['phase' => 'focus', 'pinned' => [$a, $b, $a.'X', $b]])->assertUnprocessable();
    $this->putJson('/api/v1/me/focus', ['phase' => 'focus', 'pinned' => [$a, $a]])->assertUnprocessable();
    $this->putJson('/api/v1/me/focus', ['phase' => null])->assertOk();
    $this->putJson('/api/v1/me/focus', ['phase' => 'focus'])->assertOk()->assertJsonPath('data.pinned', []);
});
