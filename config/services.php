<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // ventSSO OIDC login (venture/socialite-ventsso). Public PKCE client: the secret may stay empty.
    'ventsso' => [
        'client_id' => env('VENTSSO_CLIENT_ID', 'venttask'),
        'client_secret' => env('VENTSSO_CLIENT_SECRET', ''),
        'redirect' => env('VENTSSO_REDIRECT_URI'),
        'base_url' => env('VENTSSO_BASE_URL', 'https://sso.ventureco.app'),
        // spec 18 (H33): the signing secret of ventSSO's webhook endpoint (whsec_…); empty = no endpoint.
        'webhook_secret' => env('VENTSSO_WEBHOOK_SECRET', ''),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
