<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * Each limit counts its own requests. A bare throttle:N,1 keys only by the user, so every limited
 * route would share one counter — a burst of ordinary API reads (600 a minute) would then lock the
 * user out of changing their language (30) or creating a workspace (10).
 */
beforeEach(function () {
    Cache::flush();
    $this->sub = Tenancy::sub();
    Tenancy::profile($this->sub, 'en');
    $this->ws = Tenancy::workspace('Alpha', [$this->sub => 'owner']);
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));
});

it('keeps the profile and workspace limits apart from the API traffic', function () {
    for ($i = 0; $i < 35; $i++) {
        $this->getJson("/api/v1/w/{$this->ws['slug']}/projects")->assertOk();
    }

    $this->patchJson('/me/profile', ['locale' => 'hu'])->assertSuccessful();
    $this->postJson('/workspaces', ['name' => ''])->assertUnprocessable(); // reaches validation, not 429
});

it('still limits each route on its own', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->patchJson('/me/profile', ['locale' => 'en'])->assertSuccessful();
    }
    $this->patchJson('/me/profile', ['locale' => 'en'])->assertTooManyRequests();
    $this->getJson("/api/v1/w/{$this->ws['slug']}/projects")->assertOk();
});

it('limits the ops token guesses per address, apart from guest sign-in', function () {
    auth()->logout();
    for ($i = 0; $i < 30; $i++) {
        expect($this->getJson('/up/integrations', ['X-Ops-Token' => 'wrong'])->status())->not->toBe(429);
    }
    $this->getJson('/up/integrations', ['X-Ops-Token' => 'wrong'])->assertTooManyRequests();
    expect($this->get('/auth/redirect')->status())->not->toBe(429);
});
