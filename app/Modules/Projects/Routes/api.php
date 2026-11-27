<?php

declare(strict_types=1);

use App\Modules\Projects\Http\Controllers\ProjectController;
use App\Modules\Projects\Http\Controllers\ProjectMembersController;
use App\Modules\Projects\Http\Controllers\SectionController;
use App\Modules\Projects\Http\Controllers\TemplateController;
use App\Modules\Projects\Http\Controllers\ViewPreferencesController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'section' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/templates', TemplateController::class)->name('projects.templates');

        Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::post('/projects', [ProjectController::class, 'store'])->middleware('idempotent')->name('projects.store');
        Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
        Route::post('/projects/{project}/restore', [ProjectController::class, 'restore'])->middleware('idempotent')->name('projects.restore');

        Route::get('/projects/{project}/view-preferences', [ViewPreferencesController::class, 'show'])->name('projects.view-preferences.show');
        Route::put('/projects/{project}/view-preferences', [ViewPreferencesController::class, 'update'])->name('projects.view-preferences.update');

        Route::get('/projects/{project}/members', [ProjectMembersController::class, 'index'])->name('projects.members.index');
        Route::put('/projects/{project}/members/{sub}', [ProjectMembersController::class, 'update'])->where('sub', '[A-Za-z0-9:._@|-]{1,255}')->name('projects.members.update');
        Route::delete('/projects/{project}/members/{sub}', [ProjectMembersController::class, 'destroy'])->where('sub', '[A-Za-z0-9:._@|-]{1,255}')->name('projects.members.destroy');
        Route::post('/projects/{project}/sections', [SectionController::class, 'store'])->middleware('idempotent')->name('sections.store');
        Route::patch('/sections/{section}', [SectionController::class, 'update'])->name('sections.update');
        Route::delete('/sections/{section}', [SectionController::class, 'destroy'])->name('sections.destroy');
    });
