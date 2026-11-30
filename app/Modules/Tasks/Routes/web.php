<?php

declare(strict_types=1);

use App\Modules\Tasks\Http\Controllers\DashboardController;
use App\Modules\Tasks\Http\Controllers\FocusPageController;
use App\Modules\Tasks\Http\Controllers\TrashController;
use App\Modules\Tasks\Http\Controllers\WorkloadController;
use Illuminate\Support\Facades\Route;

// Workspace-scoped pages (walked by TenantIsolationTest).
Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/settings/trash', [TrashController::class, 'page'])->name('trash.page');
        // M6.3 N8, N9: workspace-level Workload and Dashboard (with a project filter).
        Route::get('/workload', [WorkloadController::class, 'page'])->name('workload.page');
        Route::get('/dashboard', [DashboardController::class, 'page'])->name('dashboard.page');
        // M6.4 U7: focus mode (F, or the My Day header button).
        Route::get('/focus', FocusPageController::class)->name('focus.page');
    });
