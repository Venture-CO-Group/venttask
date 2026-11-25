<?php

declare(strict_types=1);

arch('strict types everywhere')
    ->expect('App')
    ->toUseStrictTypes();

arch('no debugging helpers')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();

arch('env() only in config')
    ->expect('env')
    ->not->toBeUsedIn('App');

arch('email only through the Mailer contract (ventMail)')
    ->expect(['Illuminate\Support\Facades\Mail', 'Illuminate\Mail\Mailer'])
    ->not->toBeUsedIn('App');

arch('contracts are interfaces')
    ->expect([
        'App\Modules\Accounts\Domain\Contracts',
        'App\Modules\Billing\Domain\Contracts',
        'App\Modules\Files\Domain\Contracts',
        'App\Modules\Import\Domain\Contracts',
        'App\Modules\Notifications\Domain\Contracts',
    ])
    ->toBeInterfaces();

arch('no AI calls in v1 (ADR-0011)')
    ->expect('App')
    ->not->toUse(['Anthropic', 'OpenAI']);
