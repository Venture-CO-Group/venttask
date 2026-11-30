<?php

declare(strict_types=1);

use App\Modules\Projects\Http\Controllers\ProjectController;
use App\Modules\Projects\Http\Controllers\ProjectMembersController;
use App\Modules\Projects\Http\Controllers\SectionController;
use App\Modules\Projects\Http\Controllers\SidebarController;
use App\Modules\Projects\Http\Controllers\StatusUpdateController;
use App\Modules\Projects\Http\Controllers\TemplateController;
use App\Modules\Projects\Http\Controllers\ViewPreferencesController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'section' => '[0-9A-HJKMNP-TV-Z]{26}', 'folder' => '[0-9A-HJKMNP-TV-Z]{26}', 'update' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/templates', TemplateController::class)->name('projects.templates');

        Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::post('/projects', [ProjectController::class, 'store'])->middleware('idempotent')->name('projects.store');
        Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
        Route::post('/projects/{project}/archive', [ProjectController::class, 'archive'])->name('projects.archive');
        Route::post('/projects/{project}/restore', [ProjectController::class, 'restore'])->middleware('idempotent')->name('projects.restore');

        // M6.1 N3, N4: the sidebar — favourites and a person's order (personal), folders (owners / admins).
        Route::get('/sidebar', [SidebarController::class, 'show'])->name('sidebar.show');
        Route::put('/sidebar/preferences', [SidebarController::class, 'preferences'])->name('sidebar.preferences');
        Route::put('/favorites', [SidebarController::class, 'orderFavorites'])->name('favorites.order');
        Route::put('/favorites/{project}', [SidebarController::class, 'favorite'])->name('favorites.store');
        Route::delete('/favorites/{project}', [SidebarController::class, 'unfavorite'])->name('favorites.destroy');
        Route::post('/folders', [SidebarController::class, 'storeFolder'])->middleware('idempotent')->name('folders.store');
        Route::patch('/folders/{folder}', [SidebarController::class, 'updateFolder'])->name('folders.update');
        Route::delete('/folders/{folder}', [SidebarController::class, 'destroyFolder'])->name('folders.destroy');

        // M6.3 N6: status updates (admins and editors post; the author edits within 15 min; delete with Undo).
        Route::get('/projects/{project}/status-updates', [StatusUpdateController::class, 'index'])->name('projects.status.index');
        Route::post('/projects/{project}/status-updates', [StatusUpdateController::class, 'store'])->middleware('idempotent')->name('projects.status.store');
        Route::patch('/status-updates/{update}', [StatusUpdateController::class, 'update'])->name('projects.status.update');
        Route::delete('/status-updates/{update}', [StatusUpdateController::class, 'destroy'])->name('projects.status.destroy');

        Route::get('/projects/{project}/view-preferences', [ViewPreferencesController::class, 'show'])->name('projects.view-preferences.show');
        Route::put('/projects/{project}/view-preferences', [ViewPreferencesController::class, 'update'])->name('projects.view-preferences.update');

        Route::get('/projects/{project}/members', [ProjectMembersController::class, 'index'])->name('projects.members.index');
        Route::put('/projects/{project}/members/{sub}', [ProjectMembersController::class, 'update'])->where('sub', '[A-Za-z0-9:._@|-]{1,255}')->name('projects.members.update');
        Route::delete('/projects/{project}/members/{sub}', [ProjectMembersController::class, 'destroy'])->where('sub', '[A-Za-z0-9:._@|-]{1,255}')->name('projects.members.destroy');
        Route::post('/projects/{project}/sections', [SectionController::class, 'store'])->middleware('idempotent')->name('sections.store');
        Route::patch('/sections/{section}', [SectionController::class, 'update'])->name('sections.update');
        Route::delete('/sections/{section}', [SectionController::class, 'destroy'])->name('sections.destroy');
    });
