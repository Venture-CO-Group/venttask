<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Api;

uses(DatabaseTransactions::class);

/*
 * M6.13 (owner, 2026-12-01; H51 (2)): the task duplicate dialog's "what to copy" choices belong to
 * the account (user_profiles.ui_prefs), so every device opens the dialog with the same ticks.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->me = $this->t['member'];
    $this->actingAs(Api::user($this->me));
});

const M613_DUPLICATE_DEFAULTS = ['description' => true, 'subtasks' => true, 'assignee' => false, 'dates' => true, 'labels' => true, 'followers' => false, 'projects' => true];

it('starts from the Figma defaults and keeps my choices on the account, for every page', function () {
    $this->get('/w/'.$this->t['ws']['slug'])->assertOk()
        ->assertInertia(fn ($page) => $page->where('preferences.duplicate', M613_DUPLICATE_DEFAULTS));

    $this->patchJson('/api/v1/me/preferences', ['duplicate' => ['assignee' => true, 'subtasks' => false]])
        ->assertOk()
        ->assertJsonPath('data.duplicate', [...M613_DUPLICATE_DEFAULTS, 'assignee' => true, 'subtasks' => false]);

    // A later partial change keeps the earlier ticks (merged, like the Pomodoro switches).
    $this->patchJson('/api/v1/me/preferences', ['duplicate' => ['followers' => true]])
        ->assertOk()
        ->assertJsonPath('data.duplicate', [...M613_DUPLICATE_DEFAULTS, 'assignee' => true, 'subtasks' => false, 'followers' => true]);

    $this->get('/w/'.$this->t['ws']['slug'])->assertOk()
        ->assertInertia(fn ($page) => $page->where('preferences.duplicate.assignee', true)->where('preferences.duplicate.followers', true)
            ->where('preferences.duplicate.subtasks', false));
});

it('is mine only: another person keeps the defaults', function () {
    $this->patchJson('/api/v1/me/preferences', ['duplicate' => ['assignee' => true]])->assertOk();

    $this->actingAs(Api::user($this->t['owner']));
    $this->get('/w/'.$this->t['ws']['slug'])->assertOk()
        ->assertInertia(fn ($page) => $page->where('preferences.duplicate', M613_DUPLICATE_DEFAULTS));
});

it('refuses unknown options and non-booleans', function () {
    $this->patchJson('/api/v1/me/preferences', ['duplicate' => ['attachments' => true]])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['duplicate']]);
    $this->patchJson('/api/v1/me/preferences', ['duplicate' => ['assignee' => 'maybe']])->assertStatus(422)
        ->assertJsonStructure(['errors' => ['duplicate.assignee']]);
});
