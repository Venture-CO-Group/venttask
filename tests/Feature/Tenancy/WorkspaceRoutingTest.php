<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/** @param array<string, mixed> $claims */
function ventSsoReturns(string $sub, array $claims = []): void
{
    $user = (new SocialiteUser)->setRaw(['sub' => $sub, ...$claims])->map([
        'id' => $sub,
        'name' => $claims['name'] ?? 'Ada Lovelace',
        'email' => $claims['email'] ?? 'ada@example.test',
    ]);
    $user->setToken('access-token');

    Socialite::shouldReceive('driver->user')->andReturn($user);
}

function profileRow(string $sub): ?object
{
    return DB::table('user_profiles')->where('sub', $sub)->first();
}

describe('workspace routing — M0.3', function () {
    it('signs in with ventSSO and creates a user profile keyed by sub', function () {
        $sub = Tenancy::sub();
        ventSsoReturns($sub, ['name' => 'Ada Lovelace', 'email' => 'ada@example.test']);

        $this->get('/auth/callback?code=x&state=y')->assertRedirect();

        $this->assertAuthenticated();
        expect(auth()->id())->toBe($sub);
        $row = profileRow($sub);
        expect($row)->not->toBeNull()
            ->and($row->name)->toBe('Ada Lovelace');
        expect(DB::getSchemaBuilder()->getColumnListing('user_profiles'))->not->toContain('password', 'id');
    });

    it('redirects the sign-in to ventSSO', function () {
        Socialite::shouldReceive('driver->redirect')->andReturn(redirect('https://sso.example.test/authorize'));

        $this->get('/auth/redirect')->assertRedirect('https://sso.example.test/authorize');
    });

    it('takes the locale from the ventSSO locale claim on first sign-in', function () {
        $sub = Tenancy::sub();
        ventSsoReturns($sub, ['locale' => 'de-AT']);

        $this->get('/auth/callback');

        expect(profileRow($sub)->locale)->toBe('de');
    });

    it('falls back to English for an unsupported locale claim, and keeps the chosen locale while ventSSO gives none ventTask speaks', function () {
        $sub = Tenancy::sub();
        ventSsoReturns($sub, ['locale' => 'fr']);
        $this->get('/auth/callback');
        expect(profileRow($sub)->locale)->toBe('en');

        DB::table('user_profiles')->where('sub', $sub)->update(['locale' => 'hu']);
        auth()->logout();
        $this->get('/auth/callback');

        expect(profileRow($sub)->locale)->toBe('hu');
    });

    it('lets ventSSO\'s language win over the local one on a later sign-in (M6.13, H42, owner 2026-12-01)', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub, 'hu');
        ventSsoReturns($sub, ['locale' => 'es']);
        $this->get('/auth/callback');

        expect(profileRow($sub)->locale)->toBe('es')->and(profileRow($sub)->sso_locale)->toBe('es');
    });

    it('mirrors workspace memberships and roles from ventSSO', function () {
        $sub = Tenancy::sub();
        $owner = Tenancy::sub();
        Tenancy::profile($owner);
        $directory = Tenancy::directory();
        $orgA = $directory->createOrganization($owner, 'Alpha', 'en');
        $orgB = $directory->createOrganization($owner, 'Bravo', 'en');
        $directory->changeRole($orgA, $sub, 'admin');
        $directory->changeRole($orgB, $sub, 'guest');

        ventSsoReturns($sub);
        $this->get('/auth/callback');

        $workspaces = collect($this->getJson('/me/workspaces')->assertOk()->json('workspaces'));
        expect($workspaces->pluck('role', 'name')->all())->toEqual(['Alpha' => 'admin', 'Bravo' => 'guest']);

        // ventSSO changes the role and removes one membership: the next sign-in mirrors it.
        $directory->changeRole($orgA, $sub, 'member');
        $directory->removeMember($orgB, $sub);
        auth()->logout();
        ventSsoReturns($sub);
        $this->get('/auth/callback');

        $workspaces = collect($this->getJson('/me/workspaces')->assertOk()->json('workspaces'));
        expect($workspaces->pluck('role', 'name')->all())->toEqual(['Alpha' => 'member']);
    });

    it('ignores a role ventTask does not know', function () {
        $sub = Tenancy::sub();
        $owner = Tenancy::sub();
        Tenancy::profile($owner);
        $directory = Tenancy::directory();
        $org = $directory->createOrganization($owner, 'Alpha', 'en');
        $directory->changeRole($org, $sub, 'superuser');

        ventSsoReturns($sub);
        $this->get('/auth/callback');

        expect($this->getJson('/me/workspaces')->json('workspaces'))->toBe([]);
    });

    it('serves /w/{slug} only to members', function () {
        $member = Tenancy::sub();
        $stranger = Tenancy::sub();
        Tenancy::profile($member);
        Tenancy::profile($stranger);
        $a = Tenancy::workspace('Alpha', [$member => 'owner']);

        $this->get('/w/'.$a['slug'])->assertRedirect('/auth/redirect');

        $this->actingAs(UserProfile::query()->findOrFail($member))
            ->get('/w/'.$a['slug'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('MyDay')
                ->where('workspace.id', $a['id'])
                ->where('workspace.role', 'owner'));

        $this->actingAs(UserProfile::query()->findOrFail($stranger))
            ->get('/w/'.$a['slug'])
            ->assertNotFound();
    });

    it('keeps two browser tabs in two workspaces independent', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);
        $a = Tenancy::workspace('Alpha', [$sub => 'owner']);
        $b = Tenancy::workspace('Bravo', [$sub => 'guest']);
        $this->actingAs(UserProfile::query()->findOrFail($sub));

        foreach ([$a, $b, $a, $b] as $tab) {
            $this->get('/w/'.$tab['slug'])
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('workspace.id', $tab['id']));
        }

        $sessionKeys = implode(',', array_keys(session()->all()));
        expect($sessionKeys)->not->toContain('workspace');
    });

    it('remembers the last used workspace on the profile and opens it after sign-in', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);
        Tenancy::workspace('Alpha', [$sub => 'owner']);
        $b = Tenancy::workspace('Bravo', [$sub => 'member']);
        $this->actingAs(UserProfile::query()->findOrFail($sub));

        $this->get('/w/'.$b['slug'])->assertOk();
        expect(profileRow($sub)->last_workspace_id)->toBe($b['id']);

        $this->get('/app')->assertRedirect('/w/'.$b['slug']);
    });

    it('sends a signed-in user without any workspace to workspace creation', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);

        $this->actingAs(UserProfile::query()->findOrFail($sub))
            ->get('/app')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Workspace/Create'));
    });

    it('creates a workspace through IdentityDirectory and caps free workspaces at 3 per account', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);
        $this->actingAs(UserProfile::query()->findOrFail($sub));

        // Joining someone else's workspace does not count against the cap.
        $owner = Tenancy::sub();
        Tenancy::profile($owner);
        Tenancy::workspace('Theirs', [$owner => 'owner', $sub => 'member']);

        foreach (['One', 'Two', 'Three'] as $name) {
            $response = $this->post('/workspaces', ['name' => $name]);
            $slug = collect($this->getJson('/me/workspaces')->json('workspaces'))->firstWhere('name', $name)['slug'];
            $response->assertRedirect('/w/'.$slug.'/welcome'); // spec 12: onboarding steps 2–4
        }

        $memberships = Tenancy::directory()->membershipsFor($sub);
        expect(collect($memberships)->where('role', 'owner')->pluck('name')->sort()->values()->all())
            ->toBe(['One', 'Three', 'Two']);

        $this->postJson('/workspaces', ['name' => 'Four'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'workspace_limit_reached')
            ->assertJsonStructure(['message', 'errors' => ['name'], 'code']);

        expect(collect(Tenancy::directory()->membershipsFor($sub))->pluck('name'))->not->toContain('Four');
    });

    it('validates the workspace name', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);

        $this->actingAs(UserProfile::query()->findOrFail($sub))
            ->postJson('/workspaces', ['name' => ''])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['name'], 'code']);
    });

    it('signs out and invalidates the session', function () {
        $sub = Tenancy::sub();
        Tenancy::profile($sub);

        $response = $this->actingAs(UserProfile::query()->findOrFail($sub))->post('/auth/logout');
        expect($response->headers->get('Location'))->toStartWith(config('services.ventsso.base_url').'/oauth/logout?');
        $this->assertGuest();
        // The page ventSSO sends back to does not sign in again by itself (a shared device stays signed out).
        $this->get('/signed-out')->assertOk()->assertInertia(fn ($p) => $p->component('Auth/SignedOut'));
    });
});
