<?php

declare(strict_types=1);

use App\Modules\Projects\Http\Controllers\ProjectPageController;
use Illuminate\Support\Facades\Route;

// Workspace-scoped pages (walked by TenantIsolationTest and ProjectVisibilityWalkerTest).
Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/projects', [ProjectPageController::class, 'index'])->name('projects.index.page');
        Route::get('/p/{project}', ProjectPageController::class)->name('projects.page');
        Route::get('/p/{project}/settings', [ProjectPageController::class, 'settings'])->name('projects.settings');
        Route::get('/p/{project}/{view}', ProjectPageController::class)->where('view', 'board|calendar|table|timeline|messages|docs|workload|dashboard|forms')->name('projects.page.view');
    });
