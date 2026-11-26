<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Accounts\Domain\Models\UserProfile;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->sub = Tenancy::sub();
    Tenancy::profile($this->sub, 'en');
    $this->ws = Tenancy::workspace('Alpha', [$this->sub => 'owner']);
    $this->actingAs(UserProfile::query()->findOrFail($this->sub));
});

function inertiaVisit(string $uri): TestResponse
{
    $version = (string) (new HandleInertiaRequests)->version(request());

    return test()->get($uri, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest']);
}

it('switches the account language with PATCH /me/profile and the next Inertia response uses it, without reload', function () {
    inertiaVisit('/w/'.$this->ws['slug'])->assertOk()->assertJsonPath('props.locale', 'en');

    $this->patch('/me/profile', ['locale' => 'de'], ['X-Inertia' => 'true'])->assertRedirect();

    inertiaVisit('/w/'.$this->ws['slug'])->assertOk()->assertJsonPath('props.locale', 'de');
    expect(DB::table('user_profiles')->where('sub', $this->sub)->value('locale'))->toBe('de');
});

it('answers a JSON profile update with the stored settings', function () {
    $this->patchJson('/me/profile', ['locale' => 'ru', 'week_start' => 0, 'timezone' => 'Europe/Budapest'])
        ->assertOk()
        ->assertExactJson(['profile' => ['locale' => 'ru', 'week_start' => 0, 'timezone' => 'Europe/Budapest']]);
});

it('rejects a language outside the five, an unknown timezone and an invalid week start', function () {
    $this->patchJson('/me/profile', ['locale' => 'fr', 'timezone' => 'Mars/Olympus', 'week_start' => 3])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['locale', 'timezone', 'week_start']]);
});

it('renders the page in the account language, set as the html lang', function () {
    DB::table('user_profiles')->where('sub', $this->sub)->update(['locale' => 'hu']);

    $this->get('/w/'.$this->ws['slug'])
        ->assertOk()
        ->assertSee('<html lang="hu"', false)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('locale', 'hu'));
});

it('keeps the language on the account, not on the workspace', function () {
    DB::table('user_profiles')->where('sub', $this->sub)->update(['locale' => 'es']);
    $other = Tenancy::sub();
    Tenancy::profile($other, 'de');
    $shared = Tenancy::workspace('Shared', [$other => 'owner', $this->sub => 'member']);

    $this->get('/w/'.$shared['slug'])->assertInertia(fn (AssertableInertia $page) => $page->where('locale', 'es'));
    expect(DB::getSchemaBuilder()->getColumnListing('workspaces'))->not->toContain('locale');
});

it('shares the week start (null = the language default) and the timezone', function () {
    $this->get('/w/'.$this->ws['slug'])
        ->assertInertia(fn (AssertableInertia $page) => $page->where('preferences.weekStart', null)->where('preferences.timezone', 'UTC'));

    $this->patchJson('/me/profile', ['week_start' => 0])->assertOk();

    $this->get('/w/'.$this->ws['slug'])->assertInertia(fn (AssertableInertia $page) => $page->where('preferences.weekStart', 0));
});

it('turns on pseudo-localisation with ?locale=xx outside production only', function () {
    $this->get('/w/'.$this->ws['slug'].'?locale=xx')->assertInertia(fn (AssertableInertia $page) => $page->where('locale', 'xx'));

    app()->detectEnvironment(fn () => 'production');
    $this->get('/w/'.$this->ws['slug'].'?locale=xx')->assertInertia(fn (AssertableInertia $page) => $page->where('locale', 'en'));
});

it('takes the browser language on first sign-in when ventSSO sends no locale claim', function (string $acceptLanguage, string $expected) {
    auth()->logout();
    $sub = Tenancy::sub();
    $user = (new SocialiteUser)->setRaw(['sub' => $sub])->map(['id' => $sub, 'name' => 'N', 'email' => 'n@example.test']);
    Socialite::shouldReceive('driver->user')->andReturn($user);

    $this->get('/auth/callback', ['Accept-Language' => $acceptLanguage]);

    expect(DB::table('user_profiles')->where('sub', $sub)->value('locale'))->toBe($expected);
})->with([
    ['ru-RU,ru;q=0.9,en;q=0.8', 'ru'],
    ['fr-FR,fr;q=0.9,es;q=0.5', 'es'],
    ['fr-FR,ja;q=0.9', 'en'],
    ['', 'en'],
]);
