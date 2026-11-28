<?php

declare(strict_types=1);

use App\Modules\Import\Http\Controllers\ImportController;
use Illuminate\Support\Facades\Route;

// Workspace-scoped pages (walked by TenantIsolationTest).
Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'run' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/import', [ImportController::class, 'page'])->name('import.page');
        Route::get('/import/{run}', [ImportController::class, 'page'])->name('import.run');
    });
