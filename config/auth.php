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
    ],

    'providers' => [
        'profiles' => [
            'driver' => 'eloquent',
            'model' => UserProfile::class,
        ],
    ],

    'passwords' => [],

];
