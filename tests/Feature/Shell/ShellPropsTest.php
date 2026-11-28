<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Accounts\Domain\Models\UserProfile;
use App\Modules\Tenancy\Application\Queries\ShellWorkspaces;
use App\Modules\Tenancy\Application\Queries\WorkspaceContextResolver;
use App\Modules\Tenancy\Domain\Contracts\WorkspaceScope;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

describe('app shell props — M0.5', function () {
    it('gives the shell every workspace of the account, with its role, inside a workspace-scoped page', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);
        $a = Tenancy::workspace('Alpha', [$sub => 'owner']);
        $b = Tenancy::workspace('Bravo', [$sub => 'guest']);
        $other = Tenancy::sub();
        Tenancy::profile($other);
        Tenancy::workspace('Theirs', [$other => 'owner']);

        $this->actingAs(UserProfile::query()->findOrFail($sub))
            ->get('/w/'.$a['slug'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('shell.workspaces.0.id', $a['id'])
                ->where('shell.workspaces.0.role', 'owner')
                ->where('shell.workspaces.1.id', $b['id'])
                ->where('shell.workspaces.1.role', 'guest')
                ->has('shell.workspaces', 2)
                ->has('shell.user.name'));
    });

    it('keeps the request scoped to the open workspace after building the shell', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);
        $a = Tenancy::workspace('Alpha', [$sub => 'owner']);
        $b = Tenancy::workspace('Bravo', [$sub => 'member']);
        $context = app(WorkspaceContextResolver::class)->forWorkspace($sub, $a['slug']);

        [$shell, $ids, $visible] = app(WorkspaceScope::class)->run($context, fn (): array => [
            app(ShellWorkspaces::class)->handle($sub),
            DB::selectOne("select current_setting('app.workspace_ids', true) as ids")->ids,
            DB::table('workspaces')->pluck('id')->all(),
        ]);

        expect(collect($shell)->pluck('id')->all())->toBe([$a['id'], $b['id']])
            ->and($ids)->toContain($a['id'])->not->toContain($b['id'])
            ->and($visible)->toBe([$a['id']]);
    });

    it('signs out from the shell with a full page visit, since the redirect ends on ventSSO', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);

        $this->actingAs(UserProfile::query()->findOrFail($sub))
            ->post('/auth/logout', [], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            // M5.6 security S1: ventSSO ends its own session too, then sends the person to "signed out".
            ->assertHeader('X-Inertia-Location', config('services.ventsso.base_url').'/oauth/logout?'.http_build_query(['client_id' => config('services.ventsso.client_id'), 'post_logout_redirect_uri' => url('/signed-out')]))
            // Nothing of this person stays on a shared device (offline queue: M1 security review B1).
            ->assertHeader('Clear-Site-Data', '"storage"');
        $this->assertGuest();
    });

    it('shares no shell with a guest', function () {
        $shared = app(HandleInertiaRequests::class)->share(Request::create('/'));

        expect(value($shared['shell']))->toBeNull();
    });

    it('opens workspace creation from the switcher even when the account already has workspaces', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);
        Tenancy::workspace('Alpha', [$sub => 'owner']);

        $this->actingAs(UserProfile::query()->findOrFail($sub))
            ->get('/workspaces/new')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Workspace/Create')
                ->has('shell.workspaces', 1));
    });
});
