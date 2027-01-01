<?php

declare(strict_types=1);

use App\Modules\Import\Http\Controllers\ImportController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (walked by the 404 tests). Owners and admins only (spec 5.3).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'run' => '[0-9A-HJKMNP-TV-Z]{26}', 'file' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/imports', [ImportController::class, 'index'])->name('imports.index');
        Route::post('/imports', [ImportController::class, 'create'])->middleware('idempotent')->name('imports.store');
        Route::get('/imports/{run}', [ImportController::class, 'show'])->name('imports.show');
        Route::delete('/imports/{run}', [ImportController::class, 'discard'])->name('imports.destroy');
        Route::post('/imports/{run}/files', [ImportController::class, 'addFile'])->middleware('idempotent')->name('imports.files.store');
        // These read whole files (up to 50 MB each): a tighter limit than the API's.
        Route::post('/imports/{run}/files/{file}/uploaded', [ImportController::class, 'uploaded'])->middleware('throttle:60,1,import-read')->name('imports.files.uploaded');
        Route::put('/imports/{run}/files/{file}/columns', [ImportController::class, 'columns'])->middleware('throttle:60,1,import-read')->name('imports.files.columns');
        Route::delete('/imports/{run}/files/{file}', [ImportController::class, 'removeFile'])->name('imports.files.destroy');
        Route::get('/imports/{run}/plan', [ImportController::class, 'plan'])->middleware('throttle:20,1,import-plan')->name('imports.plan');
        Route::put('/imports/{run}/mapping', [ImportController::class, 'map'])->name('imports.mapping');
        Route::put('/imports/{run}/options', [ImportController::class, 'configure'])->name('imports.options');
        Route::post('/imports/{run}/start', [ImportController::class, 'start'])->name('imports.start');
        Route::post('/imports/{run}/cancel', [ImportController::class, 'cancel'])->name('imports.cancel');
        Route::post('/imports/{run}/undo', [ImportController::class, 'undo'])->name('imports.undo');
        Route::get('/imports/{run}/log', [ImportController::class, 'log'])->name('imports.log');
        // spec 11.1 B, ADR-0010: tighter limit on the token check (it calls Asana).
        Route::post('/imports/{run}/asana/connect', [ImportController::class, 'asanaConnect'])->middleware('throttle:10,1,asana-connect')->name('imports.asana.connect');
        Route::get('/imports/{run}/asana/projects', [ImportController::class, 'asanaProjects'])->name('imports.asana.projects');
        Route::post('/imports/{run}/asana/projects', [ImportController::class, 'asanaChoose'])->middleware('throttle:10,1,import-choose')->name('imports.asana.choose');
        // ADR-0028: each of these is one of the monday account's counted calls.
        Route::post('/imports/{run}/monday/connect', [ImportController::class, 'mondayConnect'])->middleware('throttle:10,1,monday-connect')->name('imports.monday.connect');
        Route::get('/imports/{run}/monday/boards', [ImportController::class, 'mondayBoards'])->middleware('throttle:20,1,monday-boards')->name('imports.monday.boards');
        Route::post('/imports/{run}/monday/boards', [ImportController::class, 'mondayChoose'])->middleware('throttle:10,1,import-choose')->name('imports.monday.choose');
    });
