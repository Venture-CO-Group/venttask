<?php

declare(strict_types=1);

use App\Modules\Projects\Http\Controllers\ProjectController;
use App\Modules\Projects\Http\Controllers\ProjectMembersController;
use App\Modules\Projects\Http\Controllers\ProjectTemplateController;
use App\Modules\Projects\Http\Controllers\SavedViewController;
use App\Modules\Projects\Http\Controllers\SectionController;
use App\Modules\Projects\Http\Controllers\SidebarController;
use App\Modules\Projects\Http\Controllers\StatusUpdateController;
use App\Modules\Projects\Http\Controllers\TemplateController;
use App\Modules\Projects\Http\Controllers\ViewPreferencesController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'section' => '[0-9A-HJKMNP-TV-Z]{26}', 'folder' => '[0-9A-HJKMNP-TV-Z]{26}', 'update' => '[0-9A-HJKMNP-TV-Z]{26}', 'template' => '[0-9A-HJKMNP-TV-Z]{26}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'doc' => '[0-9A-HJKMNP-TV-Z]{26}', 'view' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/templates', TemplateController::class)->name('projects.templates');

        // M6.5 T6: templates — the gallery, saving a project or a task, applying, managing (Undo on delete and apply).
        Route::get('/project-templates', [ProjectTemplateController::class, 'index'])->name('project-templates.index');
        Route::patch('/project-templates/{template}', [ProjectTemplateController::class, 'update'])->name('project-templates.update');
        Route::delete('/project-templates/{template}', [ProjectTemplateController::class, 'destroy'])->name('project-templates.destroy');
        // M6.10 (Figma 156:26037; extras 3, 5): the manager's Duplicate and Edit content; "Duplicate project…".
        Route::post('/project-templates/{template}/duplicate', [ProjectTemplateController::class, 'duplicate'])->middleware('idempotent')->name('project-templates.duplicate');
        Route::get('/project-templates/{template}/content', [ProjectTemplateController::class, 'content'])->name('project-templates.content');
        Route::put('/project-templates/{template}/content', [ProjectTemplateController::class, 'updateContent'])->name('project-templates.content.update');
        Route::post('/projects/{project}/duplicate', [ProjectTemplateController::class, 'duplicateProject'])->middleware('idempotent')->name('projects.duplicate');
        Route::post('/projects/from-template', [ProjectTemplateController::class, 'newProject'])->middleware('idempotent')->name('project-templates.new-project');
        Route::get('/projects/{project}/template-summary', [ProjectTemplateController::class, 'summary'])->name('project-templates.summary');
        Route::post('/projects/{project}/templates', [ProjectTemplateController::class, 'saveProject'])->middleware('idempotent')->name('project-templates.save-project');
        Route::post('/projects/{project}/apply-template', [ProjectTemplateController::class, 'applyToProject'])->middleware('idempotent')->name('project-templates.apply');
        // M7.2 (b): a project doc saved as a template.
        Route::post('/docs/{doc}/templates', [ProjectTemplateController::class, 'saveDoc'])->middleware('idempotent')->name('project-templates.save-doc');
        Route::post('/tasks/{task}/templates', [ProjectTemplateController::class, 'saveTask'])->middleware('idempotent')->name('project-templates.save-task');

        Route::get('/projects', [ProjectController::class, 'index'])->middleware('api.token')->name('projects.index');
        // M7.13 (ADR-0026): where a task copied in from another of my workspaces may go.
        Route::get('/copy-destinations', [ProjectController::class, 'destinations'])->name('projects.copy-destinations');
        Route::post('/projects', [ProjectController::class, 'store'])->middleware('idempotent')->middleware('api.token')->name('projects.store');
        Route::get('/projects/{project}', [ProjectController::class, 'show'])->middleware('api.token')->name('projects.show');
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->middleware('api.token')->name('projects.update');
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->middleware('api.token')->name('projects.destroy');
        Route::post('/projects/{project}/archive', [ProjectController::class, 'archive'])->middleware('api.token')->name('projects.archive');
        Route::post('/projects/{project}/restore', [ProjectController::class, 'restore'])->middleware('idempotent')->middleware('api.token')->name('projects.restore');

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

        // M7.3 (Figma 167:26610): saved views — personal (the owner's) and shared (editors and up write).
        Route::get('/projects/{project}/saved-views', [SavedViewController::class, 'index'])->name('projects.saved-views.index');
        Route::post('/projects/{project}/saved-views', [SavedViewController::class, 'store'])->middleware('idempotent')->name('projects.saved-views.store');
        Route::get('/saved-views/{view}', [SavedViewController::class, 'show'])->name('saved-views.show');
        Route::patch('/saved-views/{view}', [SavedViewController::class, 'update'])->name('saved-views.update');
        Route::delete('/saved-views/{view}', [SavedViewController::class, 'destroy'])->name('saved-views.destroy');

        Route::get('/projects/{project}/members', [ProjectMembersController::class, 'index'])->middleware('api.token')->name('projects.members.index');
        Route::put('/projects/{project}/members/{sub}', [ProjectMembersController::class, 'update'])->where('sub', '[A-Za-z0-9:._@|-]{1,255}')->name('projects.members.update');
        Route::delete('/projects/{project}/members/{sub}', [ProjectMembersController::class, 'destroy'])->where('sub', '[A-Za-z0-9:._@|-]{1,255}')->name('projects.members.destroy');
        Route::post('/projects/{project}/sections', [SectionController::class, 'store'])->middleware('idempotent')->middleware('api.token')->name('sections.store');
        Route::patch('/sections/{section}', [SectionController::class, 'update'])->middleware('api.token')->name('sections.update');
        Route::delete('/sections/{section}', [SectionController::class, 'destroy'])->middleware('api.token')->name('sections.destroy');
    });
