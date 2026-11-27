<?php

declare(strict_types=1);

use App\Modules\Files\Http\Controllers\FileController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'file' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/tasks/{task}/files', [FileController::class, 'index'])->name('files.index');
        Route::post('/tasks/{task}/files', [FileController::class, 'store'])->middleware('idempotent')->name('files.store');
        Route::post('/files/{file}/complete', [FileController::class, 'complete'])->name('files.complete');
        Route::get('/files/{file}/download', [FileController::class, 'download'])->name('files.download');
        Route::get('/files/{file}/preview', [FileController::class, 'preview'])->name('files.preview');
        Route::delete('/files/{file}', [FileController::class, 'destroy'])->name('files.destroy');
    });
