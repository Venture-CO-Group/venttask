<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\Support\Tenancy;

uses(DatabaseTransactions::class);

/*
 * M5.6 security review B1: invitations, invite-link domains and import hand-overs trust the
 * account's e-mail address. Only an address ventSSO says is verified is kept (HUMAN-QUEUE H26:
 * ventSSO sends verified addresses only — an explicit "not verified" claim is still honoured).
 */
function signInAs(string $sub, array $raw): void
{
    $user = (new SocialiteUser)->setRaw(['sub' => $sub, ...$raw])->map(['id' => $sub, 'name' => 'N', 'email' => $raw['email'] ?? null]);
    Socialite::shouldReceive('driver->user')->andReturn($user);
    test()->get('/auth/callback');
}

it('keeps the e-mail address ventSSO marks as verified, or sends without the claim', function (array $claims) {
    $sub = Tenancy::sub();
    signInAs($sub, ['email' => 'kata@example.test', ...$claims]);

    expect(DB::table('user_profiles')->where('sub', $sub)->value('email'))->toBe('kata@example.test');
})->with([
    'verified' => [['email_verified' => true]],
    'no claim (ventSSO verifies, H26)' => [[]],
]);

it('keeps no e-mail address ventSSO says is not verified', function (mixed $flag) {
    $sub = Tenancy::sub();
    signInAs($sub, ['email' => 'victim@example.test', 'email_verified' => $flag]);

    expect(DB::table('user_profiles')->where('sub', $sub)->value('email'))->toBeNull();
})->with([false, 'false', 0, null]);
