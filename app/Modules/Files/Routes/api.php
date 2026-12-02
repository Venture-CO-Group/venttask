<?php

declare(strict_types=1);

use App\Modules\Files\Http\Controllers\CloudDriveController;
use App\Modules\Files\Http\Controllers\DriveLinkController;
use App\Modules\Files\Http\Controllers\FileController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'file' => '[0-9A-HJKMNP-TV-Z]{26}', 'link' => '[0-9A-HJKMNP-TV-Z]{26}', 'post' => '[0-9A-HJKMNP-TV-Z]{26}', 'doc' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/tasks/{task}/files', [FileController::class, 'index'])->name('files.index');
        Route::post('/tasks/{task}/files', [FileController::class, 'store'])->middleware('idempotent')->name('files.store');
        // M6.10 (extra 1): files on a project post — the same complete / download / preview / delete routes.
        Route::post('/posts/{post}/files', [FileController::class, 'storeForPost'])->middleware('idempotent')->name('files.store-post');
        // M7.2 (c): an image or an attachment on a project doc; the states of the files a page refers to.
        Route::post('/docs/{doc}/files', [FileController::class, 'storeForDoc'])->middleware('idempotent')->name('files.store-doc');
        Route::get('/docs/{doc}/files', [FileController::class, 'docFiles'])->name('files.doc');
        Route::post('/files/{file}/complete', [FileController::class, 'complete'])->name('files.complete');
        Route::get('/files/{file}/download', [FileController::class, 'download'])->name('files.download');
        Route::get('/files/{file}/preview', [FileController::class, 'preview'])->name('files.preview');
        Route::delete('/files/{file}', [FileController::class, 'destroy'])->name('files.destroy');
        // M6.8 G1: Google Drive links (ids only from the browser; Google describes the items).
        Route::post('/tasks/{task}/drive-links', [DriveLinkController::class, 'store'])->middleware(['idempotent', 'throttle:30,1,drive'])->name('drive-links.store');
        Route::delete('/drive-links/{link}', [DriveLinkController::class, 'destroy'])->name('drive-links.destroy');
        // My Google account (the picker's token is minted per opening; never cached).
        Route::get('/me/drive', [CloudDriveController::class, 'show'])->name('drive.show');
        Route::post('/me/drive/picker', [CloudDriveController::class, 'picker'])->middleware('throttle:30,1,drive')->name('drive.picker');
        Route::delete('/me/drive', [CloudDriveController::class, 'disconnect'])->middleware('throttle:30,1,drive')->name('drive.disconnect');
    });

// M6.8 G1: off to Google from a workspace page (a top-level navigation; the return page stays in this workspace).
Route::get('/w/{slug}/integrations/google/connect', [CloudDriveController::class, 'connect'])
    ->where('slug', '[a-z0-9-]{1,64}')
    ->middleware(['web', 'auth', 'throttle:20,1,drive-connect', 'workspace.scoped'])->name('drive.connect');

// Google's redirect: the one URI registered at Google (exact match), outside any workspace — the state
// it carries names the person and the workspace the connect started in (single use, ten minutes).
Route::get('/integrations/google/callback', [CloudDriveController::class, 'callback'])
    ->middleware(['web', 'auth', 'throttle:20,1,drive-connect'])->name('drive.callback');
