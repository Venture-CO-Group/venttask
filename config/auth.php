<?php

declare(strict_types=1);

use App\Modules\Accounts\Domain\Models\UserProfile;

/*
 * Identity is ventSSO's (CLAUDE.md rule 3): no users table, no passwords, no password brokers.
 * The session guard stores the ventSSO `sub` of the signed-in UserProfile.
 */
return [

    'defaults' => [
        'guard' => 'web',
        'passwords' => null,
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'profiles',
        ],
        // M7.6 (ADR-0020): a Bearer `vtk_…` key on /api/v1 — no session, no cookie (Api module).
        'api_token' => [
            'driver' => 'api_token',
            'provider' => 'profiles',
        ],
    ],

    'providers' => [
        'profiles' => [
            'driver' => 'eloquent',
            'model' => UserProfile::class,
        ],
    ],

    'passwords' => [],

];
