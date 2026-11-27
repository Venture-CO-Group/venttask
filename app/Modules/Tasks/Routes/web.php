<?php

declare(strict_types=1);

use App\Modules\Tasks\Http\Controllers\TrashController;
use Illuminate\Support\Facades\Route;

// Workspace-scoped pages (walked by TenantIsolationTest).
Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/settings/trash', [TrashController::class, 'page'])->name('trash.page');
    });
