<?php

declare(strict_types=1);

use App\Modules\Fields\Http\Controllers\FieldsController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (walked by the 404 tests: tenant isolation, private project, guest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'label' => '[0-9A-HJKMNP-TV-Z]{26}', 'field' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/labels', [FieldsController::class, 'labels'])->middleware('api.token')->name('labels.index');
        Route::post('/labels', [FieldsController::class, 'createLabel'])->middleware('idempotent')->middleware('api.token')->name('labels.store');
        Route::patch('/labels/{label}', [FieldsController::class, 'updateLabel'])->middleware('api.token')->name('labels.update');
        Route::delete('/labels/{label}', [FieldsController::class, 'deleteLabel'])->middleware('api.token')->name('labels.destroy');
        Route::post('/labels/{label}/merge', [FieldsController::class, 'mergeLabel'])->name('labels.merge');

        Route::get('/projects/{project}/extras', [FieldsController::class, 'projectExtras'])->name('fields.project');
        Route::post('/projects/{project}/fields', [FieldsController::class, 'createField'])->middleware('idempotent')->name('fields.store');
        Route::patch('/fields/{field}', [FieldsController::class, 'updateField'])->name('fields.update');
        Route::delete('/fields/{field}', [FieldsController::class, 'deleteField'])->name('fields.destroy');
        Route::post('/fields/{field}/copy', [FieldsController::class, 'copyField'])->middleware('idempotent')->name('fields.copy');

        Route::get('/tasks/{task}/extras', [FieldsController::class, 'taskExtras'])->name('fields.task');
        Route::put('/tasks/{task}/labels', [FieldsController::class, 'tagTask'])->middleware('api.token')->name('tasks.labels');
        Route::put('/tasks/{task}/fields/{field}', [FieldsController::class, 'setValue'])->name('tasks.fields.set');
    });
