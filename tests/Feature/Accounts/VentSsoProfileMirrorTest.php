<?php

declare(strict_types=1);

use App\Modules\Accounts\Application\Actions\SignInWithVentSso;
use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Domain\Contracts\IdentityDirectory;
use App\Modules\Accounts\Infrastructure\NullIdentityDirectory;
use App\Modules\Accounts\Infrastructure\VentSsoIdentityDirectory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M6.13 (H42, owner 2026-12-01): ventSSO owns the profile, the time zone and the language. A sign-in
 * mirrors what its claims carry; a `user.updated` webhook asks ventSSO (IdentityDirectory) and
 * mirrors the answer. When ventSSO gives a time zone or a language, it wins over the local choice;
 * when it gives none, the local value stays as the fallback.
 */
const MIRROR_SECRET = 'whsec_test_only_not_a_secret';

beforeEach(function () {
    config(['services.ventsso.webhook_secret' => MIRROR_SECRET]);
});

/** The OIDC callback's work, with these claims (SignInWithVentSso — the callback's action). */
function mirrorSignIn(string $sub, array $raw): void
{
    $user = (new SocialiteUser)->setRaw(['sub' => $sub, ...$raw])->map(['id' => $sub, 'name' => $raw['name'] ?? 'N', 'email' => 'n@example.test']);
    app(SignInWithVentSso::class)->handle($user);
}

function mirrorHook(object $test, string $type, array $data)
{
    $id = (string) Str::ulid();
    $body = json_encode(['id' => $id, 'type' => $type, 'created_at' => now()->toIso8601String(), 'data' => $data], JSON_THROW_ON_ERROR);
    $t = time();

    return $test->call('POST', '/hooks/ventsso', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_VENTSSO_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$body, MIRROR_SECRET),
    ], $body);
}

function mirrored(string $sub): object
{
    return DB::table('user_profiles')->where('sub', $sub)->first();
}

it('mirrors display name, photo, job title and department from the sign-in claims', function () {
    $sub = Tenancy::sub();
    mirrorSignIn($sub, ['name' => 'Kata Kovács', 'nickname' => 'Kati', 'picture' => 'https://sso.example.test/p/1.png', 'job_title' => 'Designer', 'department' => 'Product']);

    $row = mirrored($sub);
    expect($row->display_name)->toBe('Kati')
        ->and($row->photo_url)->toBe('https://sso.example.test/p/1.png')
        ->and($row->job_title)->toBe('Designer')
        ->and($row->department)->toBe('Product');

    // display_name wins over nickname; an absent claim leaves the mirror as it was.
    mirrorSignIn($sub, ['name' => 'Kata Kovács', 'display_name' => 'Kata K.']);
    $row = mirrored($sub);
    expect($row->display_name)->toBe('Kata K.')->and($row->job_title)->toBe('Designer')->and($row->photo_url)->toBe('https://sso.example.test/p/1.png');
});

it('ignores a photo that is not an https URL', function () {
    $sub = Tenancy::sub();
    mirrorSignIn($sub, ['picture' => 'javascript:alert(1)']);

    expect(mirrored($sub)->photo_url)->toBeNull();
});

it('lets ventSSO\'s time zone and language win; without them the local choice stays', function () {
    $sub = Tenancy::sub();
    mirrorSignIn($sub, ['zoneinfo' => 'Europe/Budapest', 'locale' => 'hu-HU']);
    $row = mirrored($sub);
    expect($row->timezone)->toBe('Europe/Budapest')->and($row->sso_timezone)->toBe('Europe/Budapest')
        ->and($row->locale)->toBe('hu')->and($row->sso_locale)->toBe('hu');

    // A local change is overruled at the next sign-in while ventSSO keeps its values.
    DB::table('user_profiles')->where('sub', $sub)->update(['timezone' => 'UTC', 'locale' => 'de']);
    mirrorSignIn($sub, ['zoneinfo' => 'Europe/Budapest', 'locale' => 'hu']);
    expect(mirrored($sub)->timezone)->toBe('Europe/Budapest')->and(mirrored($sub)->locale)->toBe('hu');

    // ventSSO stops giving them (or gives an unknown zone / a language ventTask does not speak): the
    // local values stay and are the person's own again.
    DB::table('user_profiles')->where('sub', $sub)->update(['timezone' => 'America/Mexico_City']);
    mirrorSignIn($sub, ['zoneinfo' => 'Mars/Olympus', 'locale' => 'fr']);
    $row = mirrored($sub);
    expect($row->timezone)->toBe('America/Mexico_City')->and($row->sso_timezone)->toBeNull()
        ->and($row->locale)->toBe('hu')->and($row->sso_locale)->toBeNull();
});

it('marks the time zone and language as ventSSO\'s in the shared preferences while they come from there', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    $settings = app(AccountSettings::class);
    expect($settings->preferences($sub)['sso'])->toBe(['locale' => false, 'timezone' => false]);

    DB::table('user_profiles')->where('sub', $sub)->update(['sso_timezone' => 'Europe/Berlin', 'timezone' => 'Europe/Berlin']);
    Tenancy::directory()->writeOnly(['name']);
    expect($settings->preferences($sub)['sso'])->toBe(['locale' => false, 'timezone' => true]);

    // ventSSO can take the change from here (H42 write path): editable, it goes there.
    Tenancy::directory()->writeOnly(['name', 'timezone']);
    expect($settings->preferences($sub)['sso'])->toBe(['locale' => false, 'timezone' => false]);
});

it('refreshes the mirror on user.updated from what ventSSO answers', function () {
    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    Tenancy::directory()->setUser($sub, ['name' => 'New Name', 'locale' => 'es', 'job_title' => 'Lead']);

    expect(mirrorHook($this, 'user.updated', ['user' => $sub, 'fields' => ['name', 'locale']])->status())->toBe(204);

    $row = mirrored($sub);
    expect($row->name)->toBe('New Name')->and($row->locale)->toBe('es')->and($row->sso_locale)->toBe('es')->and($row->job_title)->toBe('Lead')
        // The Admin API has no zoneinfo: its absence does not clear the local one.
        ->and($row->timezone)->toBe('UTC');
});

it('does nothing on user.updated for someone who never used ventTask, or when ventSSO does not answer', function () {
    $stranger = Tenancy::sub();
    Tenancy::directory()->setUser($stranger, ['name' => 'Stranger']);
    expect(mirrorHook($this, 'user.updated', ['user' => $stranger])->status())->toBe(204)
        ->and(DB::table('user_profiles')->where('sub', $stranger)->exists())->toBeFalse();

    $sub = Tenancy::sub();
    Tenancy::profile($sub);
    expect(mirrorHook($this, 'user.updated', ['user' => $sub])->status())->toBe(204)
        ->and(mirrored($sub)->name)->toBe('Test '.$sub);
});

it('review S4: reads the ventSSO Admin API user (v1.12 UserResource names) on user.updated', function () {
    $sub = (string) random_int(100_000_000, 999_999_999);
    Tenancy::profile($sub);
    DB::table('user_profiles')->where('sub', $sub)->update(['photo_url' => 'https://cdn.example.test/me.png']);
    config([
        'venttask.live_flags.ventsso' => true,
        'venttask.ventsso.base_url' => 'https://sso.example.test',
        'venttask.ventsso.admin_client_id' => 'id',
        'venttask.ventsso.admin_client_secret' => 'secret',
    ]);
    app()->forgetInstance(IdentityDirectory::class);
    app()->instance(IdentityDirectory::class, app(VentSsoIdentityDirectory::class));
    cache()->forget('ventsso-admin-token:admin:users:profile:write');
    // The live shape (ventSSO PR #46): no photo field; the OIDC names only for zoneinfo.
    Http::fake([
        'sso.example.test/oauth/token' => Http::response(['access_token' => 'tok']),
        "sso.example.test/api/admin/v1/users/{$sub}" => Http::sequence()
            ->push(['data' => ['id' => (int) $sub, 'name' => 'Anna Kovács', 'display_name' => 'Anna', 'email' => 'anna@example.test', 'locale' => 'hu', 'zoneinfo' => 'Europe/Budapest', 'job_title' => 'Designer', 'department' => 'Product', 'version' => 7]])
            ->push(['data' => ['id' => (int) $sub, 'name' => 'Anna Kovács', 'display_name' => null, 'locale' => null, 'zoneinfo' => null, 'job_title' => 'Designer', 'department' => 'Product', 'version' => 8]]),
    ]);

    expect(mirrorHook($this, 'user.updated', ['user' => $sub])->status())->toBe(204);
    $row = mirrored($sub);
    expect($row->name)->toBe('Anna Kovács')->and($row->display_name)->toBe('Anna')
        ->and($row->locale)->toBe('hu')->and($row->sso_locale)->toBe('hu')
        ->and($row->timezone)->toBe('Europe/Budapest')->and($row->sso_timezone)->toBe('Europe/Budapest')
        ->and($row->job_title)->toBe('Designer')->and($row->department)->toBe('Product')
        // no photo field in the Admin API: the photo from the last sign-in stays
        ->and($row->photo_url)->toBe('https://cdn.example.test/me.png')
        // the address is mirrored only at sign-in (verified-address rule)
        ->and($row->email)->toBe($sub.'@example.test');

    // ventSSO no longer has a time zone or a language: the local values stay, no longer ventSSO's.
    expect(mirrorHook($this, 'user.updated', ['user' => $sub])->status())->toBe(204);
    $row = mirrored($sub);
    expect($row->sso_locale)->toBeNull()->and($row->sso_timezone)->toBeNull()
        ->and($row->locale)->toBe('hu')->and($row->timezone)->toBe('Europe/Budapest');
    Http::assertSent(fn ($request) => $request->url() === "https://sso.example.test/api/admin/v1/users/{$sub}");
    // Owner decision 2026-12-02: the narrow profile key, never a global admin:users:read.
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/oauth/token') && $request['scope'] === 'admin:users:profile:write');
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/oauth/token') && $request['scope'] === 'admin:users:read');
});

it('re-review 4: skips silently a user.updated for someone who is not a user of the ventTask app in ventSSO (404)', function () {
    $sub = (string) random_int(100_000_000, 999_999_999);
    Tenancy::profile($sub);
    config([
        'venttask.live_flags.ventsso' => true,
        'venttask.ventsso.base_url' => 'https://sso.example.test',
        'venttask.ventsso.admin_client_id' => 'id',
        'venttask.ventsso.admin_client_secret' => 'secret',
    ]);
    app()->instance(IdentityDirectory::class, app(VentSsoIdentityDirectory::class));
    cache()->forget('ventsso-admin-token:admin:users:profile:write');
    Http::fake([
        'sso.example.test/oauth/token' => Http::response(['access_token' => 'tok']),
        "sso.example.test/api/admin/v1/users/{$sub}" => Http::response(['error' => 'not_found'], 404),
    ]);
    Log::spy();

    expect(mirrorHook($this, 'user.updated', ['user' => $sub])->status())->toBe(204)
        ->and(mirrored($sub)->name)->toBe('Test '.$sub);
    Log::shouldNotHaveReceived('warning');
});

it('has a Null directory that knows nobody', function () {
    expect((new NullIdentityDirectory)->userProfile('1'))->toBeNull()
        ->and(app(IdentityDirectory::class)->userProfile('nobody'))->toBeNull();
});
