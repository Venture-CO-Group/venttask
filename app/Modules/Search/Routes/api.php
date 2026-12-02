<?php

declare(strict_types=1);

use App\Modules\Search\Http\Controllers\RecentController;
use App\Modules\Search\Http\Controllers\SearchController;
use Illuminate\Support\Facades\Route;

// ⌘K across my workspaces (personal scope): only my current memberships, checked per hit.
Route::middleware(['web', 'auth', 'throttle:search', 'workspace.personal'])
    ->get('/api/v1/search', SearchController::class)->name('search');

// M6.1 U2: what I opened last in this workspace (walked by the 404 tests: TenantIsolation, ProjectVisibilityWalker).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'doc' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/recent', [RecentController::class, 'index'])->name('recent.index');
        Route::put('/recent/tasks/{task}', [RecentController::class, 'task'])->name('recent.task');
        Route::put('/recent/projects/{project}', [RecentController::class, 'project'])->name('recent.project');
        // M7.2 (a): a project doc I opened.
        Route::put('/recent/docs/{doc}', [RecentController::class, 'doc'])->name('recent.doc');
    });
