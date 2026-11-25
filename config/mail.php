<?php

declare(strict_types=1);

/*
 * E-mail belongs to ventMail (CLAUDE.md rule 3). The app sends through the
 * App\Modules\Notifications\Domain\Contracts\Mailer contract only. The Laravel
 * mail stack is kept on log/array transports so nothing can leave the box,
 * even if a vendor package tries to send.
 */

return [

    'default' => env('MAIL_MAILER', 'log'),

    'mailers' => [

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

    ],

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'no-reply@task.ventureco.app'),
        'name' => env('MAIL_FROM_NAME', 'ventTask'),
    ],

];
