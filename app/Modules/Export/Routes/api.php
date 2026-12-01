<?php

declare(strict_types=1);

use App\Modules\Export\Http\Controllers\DeletedWorkspaceExportController;
use App\Modules\Export\Http\Controllers\ExportController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (walked by the 404 tests).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'export' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/projects/{project}/export', [ExportController::class, 'project'])->middleware('throttle:30,1,project-export')->name('projects.export');
        // M6.10 extra 4 (Figma 156:26226): "Export…" — now, or queued with an Inbox line.
        Route::post('/projects/{project}/exports', [ExportController::class, 'requestProject'])->middleware(['idempotent', 'throttle:30,1,project-export'])->name('projects.exports.store');
        Route::get('/exports', [ExportController::class, 'index'])->name('exports.index');
        Route::post('/exports', [ExportController::class, 'request'])->middleware(['idempotent', 'throttle:60,60,workspace-export'])->name('exports.store');
        Route::get('/exports/{export}/download', [ExportController::class, 'download'])->name('exports.download');
    });

// M6.12 (spec 18): a deleted workspace's archive, from the owner's account (the workspace itself is 404).
Route::prefix('/api/v1/me/deleted-workspaces/{workspace}')
    ->where(['workspace' => '[0-9A-HJKMNP-TV-Z]{26}', 'export' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:120,1,api', 'workspace.personal'])
    ->group(function (): void {
        Route::get('/exports', [DeletedWorkspaceExportController::class, 'index'])->name('deleted-workspaces.exports.index');
        Route::post('/exports', [DeletedWorkspaceExportController::class, 'request'])->middleware(['idempotent', 'throttle:60,60,workspace-export'])->name('deleted-workspaces.exports.store');
        Route::get('/exports/{export}/download', [DeletedWorkspaceExportController::class, 'download'])->name('deleted-workspaces.exports.download');
    });
