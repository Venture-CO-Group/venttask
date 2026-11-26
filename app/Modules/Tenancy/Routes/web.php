<?php

declare(strict_types=1);

use App\Modules\Tenancy\Http\Controllers\CreateWorkspaceController;
use App\Modules\Tenancy\Http\Controllers\HomeController;
use App\Modules\Tenancy\Http\Controllers\MyWorkspacesController;
use App\Modules\Tenancy\Http\Controllers\WorkspaceHomeController;
use App\Modules\Tenancy\Http\Controllers\WorkspaceMembersController;
use App\Modules\Tenancy\Http\Middleware\ScopeToMyWorkspaces;
use App\Modules\Tenancy\Http\Middleware\ScopeToWorkspace;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware(['web', 'auth'])->group(function (): void {
    // Personal, cross-workspace context.
    Route::middleware(ScopeToMyWorkspaces::class)->group(function (): void {
        Route::get('/', HomeController::class)->name('home');
        Route::get('/me/workspaces', MyWorkspacesController::class)->name('me.workspaces');
        Route::get('/workspaces/new', fn () => Inertia::render('Workspace/Create'))->name('workspaces.create');
    });

    Route::post('/workspaces', CreateWorkspaceController::class)
        ->middleware(['throttle:10,1,create-workspace', 'idempotent'])
        ->name('workspaces.store');

    // Workspace-scoped context. Every route here is walked by the 404 test (TenantIsolationTest).
    Route::prefix('/w/{slug}')
        ->where(['slug' => '[a-z0-9-]{1,64}'])
        ->middleware(ScopeToWorkspace::class)
        ->group(function (): void {
            Route::get('/', WorkspaceHomeController::class)->name('workspace.home');
        });

    Route::get('/api/v1/w/{slug}/members', WorkspaceMembersController::class)
        ->where(['slug' => '[a-z0-9-]{1,64}'])
        ->middleware(['throttle:600,1,api', ScopeToWorkspace::class])
        ->name('workspace.members');
});
