<?php

declare(strict_types=1);

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Infrastructure\NullIdentityDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.1 (spec 23, Figma 135:15751): the profile belongs to ventSSO (rule 3). ventTask writes it through
 * IdentityDirectory::updateProfile first and mirrors it only after ventSSO took it; `bio` is ventTask's
 * own. One edits only one's own profile (no {sub} in the URL), with If-Match on the profile version.
 */
beforeEach(function () {
    $this->t = Api::team();
    $this->me = $this->t['member'];
    $this->actingAs(Api::user($this->me));
    $this->directory = Tenancy::directory();
});

function m61ProfileRow(string $sub): object
{
    return DB::table('user_profiles')->where('sub', $sub)->first();
}

describe('settings · profile — M6.1', function () {
    it('shows my own profile, which fields ventSSO can write and the ventSSO links with a way back', function () {
        $this->getJson("/api/v1/me/profile?return=/w/{$this->t['ws']['slug']}/settings/profile")->assertOk()
            ->assertHeader('ETag', '"1"')
            ->assertJsonPath('data.name', 'Test '.$this->me)
            ->assertJsonPath('data.email', $this->me.'@example.test')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.writable', ['name', 'display_name', 'job_title', 'department', 'bio'])
            ->assertJsonPath('data.sso.profile', config('services.ventsso.base_url').'/account/profile?return_to='.rawurlencode(config('app.url')."/w/{$this->t['ws']['slug']}/settings/profile"));
    });

    it('never builds a way back to another site', function () {
        $this->getJson('/api/v1/me/profile?return=https://evil.example/x')->assertOk()
            ->assertJsonPath('data.sso.security', config('services.ventsso.base_url').'/account/security?return_to='.rawurlencode(rtrim((string) config('app.url'), '/').'/'));
    });

    it('writes ventSSO first, then the mirror, with the idempotency key, and bumps the version', function () {
        $this->patchJson('/api/v1/me/profile', ['name' => 'Vezér Tamás', 'job_title' => 'Managing Director', 'bio' => 'Ask me about Venture apps.'], [...Api::ifMatch(1), 'Idempotency-Key' => 'k-1'])
            ->assertOk()->assertHeader('ETag', '"2"')
            ->assertJsonPath('data.name', 'Vezér Tamás')->assertJsonPath('data.version', 2);

        // The client's key is namespaced to ventTask, the action and the person before it reaches
        // ventSSO (final M6 review, S5): nobody's key can collide with another app's or person's.
        $sent = 'venttask:profile:'.$this->me.':'.hash('sha256', 'k-1');
        expect(array_keys($this->directory->profileWrites))->toBe([$sent])
            ->and($this->directory->profileWrites[$sent])->toBe(['sub' => $this->me, 'fields' => ['name' => 'Vezér Tamás', 'job_title' => 'Managing Director']])
            ->and(m61ProfileRow($this->me))->toMatchObject(['name' => 'Vezér Tamás', 'job_title' => 'Managing Director', 'bio' => 'Ask me about Venture apps.', 'profile_version' => 2]);
    });

    it('asks for If-Match and answers a stale version with 409 and the current profile', function () {
        $this->patchJson('/api/v1/me/profile', ['name' => 'X'])->assertStatus(428)->assertJsonPath('code', 'if_match_required');
        $this->patchJson('/api/v1/me/profile', ['department' => 'IT'], Api::ifMatch(1))->assertOk();

        $this->patchJson('/api/v1/me/profile', ['department' => 'Sales'], Api::ifMatch(1))->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')->assertJsonPath('current.department', 'IT');
        expect(m61ProfileRow($this->me)->department)->toBe('IT');
    });

    it('keeps everything as it was when ventSSO refuses (the client puts the field back)', function () {
        $this->directory->failProfileWrites();

        $this->patchJson('/api/v1/me/profile', ['name' => 'Nope'], Api::ifMatch(1))->assertStatus(502)->assertJsonPath('code', 'identity_unavailable');
        expect(m61ProfileRow($this->me))->toMatchObject(['name' => 'Test '.$this->me, 'profile_version' => 1]);
    });

    it('refuses a field ventSSO cannot write — read-only here, edited in ventSSO', function () {
        $this->directory->writeOnly(['name', 'locale']); // what ventSSO v1.11's Admin API writes

        $this->getJson('/api/v1/me/profile')->assertJsonPath('data.writable', ['name', 'bio']);
        $this->patchJson('/api/v1/me/profile', ['job_title' => 'CEO'], Api::ifMatch(1))->assertStatus(422)
            ->assertJsonPath('code', 'profile_field_read_only')->assertJsonPath('fields', ['job_title']);
        expect(m61ProfileRow($this->me)->job_title)->toBeNull()
            ->and($this->directory->profileWrites)->toBe([]);
    });

    it('saves the bio without ventSSO, and the Null driver leaves every ventSSO field read-only', function () {
        $this->app->instance(IdentityDirectory::class, new NullIdentityDirectory);

        $this->getJson('/api/v1/me/profile')->assertJsonPath('data.writable', ['bio']);
        $this->patchJson('/api/v1/me/profile', ['bio' => 'Hello'], Api::ifMatch(1))->assertOk()->assertJsonPath('data.bio', 'Hello');
        $this->patchJson('/api/v1/me/profile', ['name' => 'X'], Api::ifMatch(2))->assertStatus(422);
    });

    it('is only ever my own profile: no way to aim at another account, and none without a session', function () {
        $other = $this->t['member2'];
        $this->patchJson('/api/v1/me/profile', ['sub' => $other, 'name' => 'Mallory'], Api::ifMatch(1))->assertOk();

        expect(m61ProfileRow($other)->name)->toBe('Test '.$other)
            ->and(m61ProfileRow($this->me)->name)->toBe('Mallory');

        auth()->logout();
        $this->patchJson('/api/v1/me/profile', ['name' => 'Eve'], Api::ifMatch(2))->assertUnauthorized();
        $this->getJson('/api/v1/me/profile')->assertUnauthorized();
    });

    it('requires a name and keeps every field to its length', function () {
        $this->patchJson('/api/v1/me/profile', ['name' => '', 'bio' => str_repeat('a', 501)], Api::ifMatch(1))->assertStatus(422)
            ->assertJsonStructure(['errors' => ['name', 'bio']]);
    });

    it('sends the new language to ventSSO when it can write it, and never lets a refusal block the switch', function () {
        $this->patchJson('/me/profile', ['locale' => 'de'])->assertOk();
        expect(array_values($this->directory->profileWrites)[0]['fields'])->toBe(['locale' => 'de']);

        $this->directory->failProfileWrites();
        $this->patchJson('/me/profile', ['locale' => 'hu'])->assertOk();
        expect(m61ProfileRow($this->me)->locale)->toBe('hu');
    });
});

describe('settings · appearance — M6.1', function () {
    it('keeps theme, density, date format, toast time and motion per person, shared with every page', function () {
        $this->patchJson('/api/v1/me/preferences', ['theme' => 'system', 'density' => 'compact', 'date_format' => 'iso', 'toast_seconds' => 12, 'reduce_motion' => true])
            ->assertOk()->assertJsonPath('data', ['theme' => 'system', 'density' => 'compact', 'date_format' => 'iso', 'toast_seconds' => 12, 'reduce_motion' => true, 'pomodoro' => ['focus' => 25, 'short' => 5, 'long' => 15, 'rounds' => 4, 'log' => true, 'sound' => true, 'auto_start' => false], 'duplicate' => AccountSettings::DUPLICATE]);

        $this->get('/w/'.$this->t['ws']['slug'])->assertOk()
            ->assertSee('data-density="compact"', false)->assertSee('data-motion="reduce"', false)
            ->assertInertia(fn ($page) => $page->where('preferences.theme', 'system')->where('preferences.density', 'compact')
                ->where('preferences.dateFormat', 'iso')->where('preferences.toastSeconds', 12)->where('preferences.reduceMotion', true)
                ->where('preferences.lightTheme', true));
    });

    it('offers the light theme by default (H43), renders it before the first paint, and keeps the flag as a kill switch', function () {
        $this->patchJson('/api/v1/me/preferences', ['theme' => 'light'])->assertOk()->assertJsonPath('data.theme', 'light');
        $this->get('/w/'.$this->t['ws']['slug'])->assertSee('data-theme="light"', false)->assertSee('data-app="task"', false);

        config(['venttask.features.light_theme' => false]); // switched off: dark, the choice kept, light refused
        $this->get('/w/'.$this->t['ws']['slug'])->assertSee('data-theme="dark"', false);
        expect(json_decode((string) m61ProfileRow($this->me)->ui_prefs, true)['theme'])->toBe('light');
        $this->patchJson('/api/v1/me/preferences', ['theme' => 'light'])->assertStatus(422);
    });

    it('resolves "system" on the server from the browser\'s colour-scheme hint, and asks for the hint', function () {
        $this->patchJson('/api/v1/me/preferences', ['theme' => 'system'])->assertOk();
        $url = '/w/'.$this->t['ws']['slug'];

        $this->get($url)->assertSee('data-theme="dark"', false)
            ->assertHeader('Accept-CH', 'Sec-CH-Prefers-Color-Scheme')
            ->assertHeader('Critical-CH', 'Sec-CH-Prefers-Color-Scheme');
        expect($this->get($url)->headers->get('Vary'))->toContain('Sec-CH-Prefers-Color-Scheme');
        $this->get($url, ['Sec-CH-Prefers-Color-Scheme' => 'light'])->assertSee('data-theme="light"', false);
        $this->get($url, ['Sec-CH-Prefers-Color-Scheme' => 'dark'])->assertSee('data-theme="dark"', false);
        // A forged value is not a theme.
        $this->get($url, ['Sec-CH-Prefers-Color-Scheme' => '"><script>'])->assertSee('data-theme="dark"', false);
    });

    it('refuses values outside the lists', function () {
        $this->patchJson('/api/v1/me/preferences', ['density' => 'tiny', 'toast_seconds' => 1, 'date_format' => 'yyyy'])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['density', 'toast_seconds', 'date_format']]);
    });
});

describe('settings modal deep links — M6.1', function () {
    it('opens each tab inside the workspace, and the old URLs lead to their tab', function () {
        $slug = $this->t['ws']['slug'];
        foreach (['profile', 'appearance', 'notifications', 'out-of-office', 'shortcuts', 'integrations', 'my-data'] as $tab) {
            $this->get("/w/{$slug}/settings/{$tab}")->assertOk()
                ->assertInertia(fn ($page) => $page->component('Settings/Personal')->where('tab', $tab));
        }
        $this->get("/w/{$slug}/settings/account")->assertRedirect("/w/{$slug}/settings/my-data");
        $this->get("/w/{$slug}/settings/nope")->assertNotFound();
    });

    it('is 404 in a workspace I am not in', function () {
        $other = Api::team('Beta');
        $this->get("/w/{$other['ws']['slug']}/settings/profile")->assertNotFound();
    });
});
