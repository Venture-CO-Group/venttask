<?php

declare(strict_types=1);

$modules = ['Platform', 'Tenancy', 'Accounts', 'Projects', 'Tasks', 'Fields', 'Collaboration', 'Files', 'Notifications', 'Search', 'Import', 'Export', 'Billing', 'Localization', 'Realtime', 'Api'];

foreach ($modules as $from) {
    foreach ($modules as $to) {
        if ($from === $to) {
            continue;
        }

        arch("{$from} does not reach into {$to} internals")
            ->expect("App\\Modules\\{$from}")
            ->not->toUse([
                "App\\Modules\\{$to}\\Infrastructure",
                "App\\Modules\\{$to}\\Http",
                "App\\Modules\\{$to}\\Application\\Actions",
                "App\\Modules\\{$to}\\Database",
                // Eloquent models are internal too: other modules read through Application\Queries.
                "App\\Modules\\{$to}\\Domain\\Models",
            ]);
    }
}

arch('only Tenancy turns a sub into a workspace context (the lookups bypass RLS by design)')
    ->expect('App\\Modules\\Tenancy\\Application\\Queries\\WorkspaceContextResolver')
    ->toOnlyBeUsedIn('App\\Modules\\Tenancy');
