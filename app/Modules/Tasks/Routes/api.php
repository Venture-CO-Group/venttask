<?php

declare(strict_types=1);

use App\Modules\Tasks\Http\Controllers\AiSettingsController;
use App\Modules\Tasks\Http\Controllers\AssistantController;
use App\Modules\Tasks\Http\Controllers\AutomationsController;
use App\Modules\Tasks\Http\Controllers\BoardController;
use App\Modules\Tasks\Http\Controllers\ClaudeProjectLinkController;
use App\Modules\Tasks\Http\Controllers\CopyToWorkspaceController;
use App\Modules\Tasks\Http\Controllers\DashboardController;
use App\Modules\Tasks\Http\Controllers\FollowController;
use App\Modules\Tasks\Http\Controllers\FormController;
use App\Modules\Tasks\Http\Controllers\IntegrationsController;
use App\Modules\Tasks\Http\Controllers\InternalTodayController;
use App\Modules\Tasks\Http\Controllers\MyDayController;
use App\Modules\Tasks\Http\Controllers\PublicBoardLinkController;
use App\Modules\Tasks\Http\Controllers\TaskController;
use App\Modules\Tasks\Http\Controllers\TaskLevelController;
use App\Modules\Tasks\Http\Controllers\TaskRefController;
use App\Modules\Tasks\Http\Controllers\TimeController;
use App\Modules\Tasks\Http\Controllers\TrashController;
use App\Modules\Tasks\Http\Controllers\WorkloadController;
use Illuminate\Support\Facades\Route;

// /api/v1/w/{slug}: workspace-scoped (every route is walked by the 404 test, TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'project' => '[0-9A-HJKMNP-TV-Z]{26}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}', 'reminder' => '[0-9A-HJKMNP-TV-Z]{26}', 'entry' => '[0-9A-HJKMNP-TV-Z]{26}', 'form' => '[0-9A-HJKMNP-TV-Z]{26}', 'rule' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.scoped'])
    ->group(function (): void {
        // M6.9 (ADR-0016): "Ask ventTask" — a plan to preview, then Apply (rate limits and quota in the Action).
        Route::post('/assistant/plan', [AssistantController::class, 'plan'])->middleware(['idempotent:secret', 'throttle:30,1,assistant'])->name('assistant.plan');
        // Extra 7: Workspace settings → AI (usage against the monthly and daily quotas).
        Route::get('/assistant/settings', [AiSettingsController::class, 'show'])->name('assistant.settings');
        Route::post('/assistant/requests/{aiRequest}/apply', [AssistantController::class, 'apply'])->where('aiRequest', '[0-9A-HJKMNP-TV-Z]{26}')->middleware(['idempotent:secret', 'throttle:30,1,assistant'])->name('assistant.apply');
        // M7.12 (ADR-0025): a task's subtask breakdown (Apply: the route above) and its summary (nothing
        // written until "Insert as comment", which posts the very summary that was shown).
        Route::post('/assistant/tasks/{task}/breakdown', [AssistantController::class, 'breakdown'])->where('task', '[0-9A-HJKMNP-TV-Z]{26}')->middleware(['idempotent:secret', 'throttle:30,1,assistant'])->name('assistant.breakdown');
        Route::post('/assistant/tasks/{task}/summary', [AssistantController::class, 'summary'])->where('task', '[0-9A-HJKMNP-TV-Z]{26}')->middleware(['idempotent:secret', 'throttle:30,1,assistant'])->name('assistant.summary');
        Route::post('/assistant/requests/{aiRequest}/comment', [AssistantController::class, 'insertSummary'])->where('aiRequest', '[0-9A-HJKMNP-TV-Z]{26}')->middleware(['idempotent:secret', 'throttle:30,1,assistant'])->name('assistant.comment');
        // M6.8 I1 / I2: my own calendar feed and e-mail-to-task address (Settings · Integrations). Personal
        // (keyed by me, every workspace), but under the open workspace so Regenerate / Turn off carry an Undo.
        Route::get('/me/integrations', [IntegrationsController::class, 'show'])->name('integrations.show');
        Route::post('/me/integrations/{kind}', [IntegrationsController::class, 'issue'])->whereIn('kind', ['calendar', 'email'])->middleware(['idempotent', 'throttle:30,1,integrations'])->name('integrations.issue');
        Route::delete('/me/integrations/{kind}', [IntegrationsController::class, 'revoke'])->whereIn('kind', ['calendar', 'email'])->middleware('throttle:30,1,integrations')->name('integrations.revoke');
        Route::patch('/me/integrations/calendar', [IntegrationsController::class, 'updateCalendar'])->name('integrations.calendar.update');
        Route::patch('/me/integrations/email', [IntegrationsController::class, 'updateEmail'])->name('integrations.email.update');
        // M7.9 (ADR-0023): a project's read-only public board link (project admin; the answer carries the link).
        Route::get('/projects/{project}/public-link', [PublicBoardLinkController::class, 'show'])->name('public-link.show');
        Route::post('/projects/{project}/public-link', [PublicBoardLinkController::class, 'store'])->middleware('idempotent:secret')->name('public-link.store');
        Route::post('/projects/{project}/public-link/regenerate', [PublicBoardLinkController::class, 'regenerate'])->middleware('idempotent:secret')->name('public-link.regenerate');
        Route::patch('/projects/{project}/public-link', [PublicBoardLinkController::class, 'update'])->name('public-link.update');
        Route::delete('/projects/{project}/public-link', [PublicBoardLinkController::class, 'destroy'])->name('public-link.destroy');
        // M6.6 E3: a project's public forms (owner, admin, project admin).
        // M7.8 (ADR-0022): a project's automation rules (who sees the project reads; the project admin manages) and their run log.
        Route::get('/projects/{project}/automations', [AutomationsController::class, 'index'])->name('automations.index');
        Route::post('/projects/{project}/automations', [AutomationsController::class, 'store'])->middleware(['idempotent', 'throttle:60,1,automation-write'])->name('automations.store');
        Route::get('/projects/{project}/automations/runs', [AutomationsController::class, 'runs'])->name('automations.runs');
        Route::patch('/automations/{rule}', [AutomationsController::class, 'update'])->middleware('throttle:60,1,automation-write')->name('automations.update');
        Route::put('/automations/{rule}/enabled', [AutomationsController::class, 'enabled'])->middleware('throttle:60,1,automation-write')->name('automations.enabled');
        Route::post('/automations/{rule}/resume', [AutomationsController::class, 'resume'])->middleware('throttle:60,1,automation-write')->name('automations.resume');
        Route::post('/automations/{rule}/duplicate', [AutomationsController::class, 'duplicate'])->middleware(['idempotent', 'throttle:60,1,automation-write'])->name('automations.duplicate');
        Route::delete('/automations/{rule}', [AutomationsController::class, 'destroy'])->middleware('throttle:60,1,automation-write')->name('automations.destroy');
        Route::get('/projects/{project}/forms', [FormController::class, 'index'])->name('forms.index');
        Route::post('/projects/{project}/forms', [FormController::class, 'store'])->middleware('idempotent')->name('forms.store');
        Route::get('/forms/{form}', [FormController::class, 'show'])->name('forms.show');
        Route::patch('/forms/{form}', [FormController::class, 'update'])->name('forms.update');
        Route::post('/forms/{form}/duplicate', [FormController::class, 'duplicate'])->middleware('idempotent')->name('forms.duplicate');
        Route::post('/forms/{form}/link', [FormController::class, 'regenerate'])->name('forms.regenerate');
        Route::delete('/forms/{form}', [FormController::class, 'destroy'])->name('forms.destroy');
        Route::get('/projects/{project}/tasks', BoardController::class)->middleware('api.token')->name('projects.board');
        // M7.2a (rule 2): who may be assigned here — the assignee picker locks the others.
        Route::get('/projects/{project}/assignable', [BoardController::class, 'assignable'])->name('projects.assignable');
        // M6.3 N8, N9: the Workload and the Dashboard (a project via ?project=, else the workspace).
        Route::get('/workload', [WorkloadController::class, 'index'])->name('workload.index');
        Route::put('/capacity/{sub}', [WorkloadController::class, 'capacity'])->where('sub', '[A-Za-z0-9:._@|-]{1,255}')->name('capacity.update');
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.index');
        Route::get('/trash', TrashController::class)->name('trash.index');
        // For good (rule 4: the client confirms): one task, one project, or everything the person can see.
        Route::delete('/trash', [TrashController::class, 'empty'])->name('trash.empty');
        Route::delete('/trash/tasks/{task}', [TrashController::class, 'purgeTask'])->name('trash.tasks.purge');
        Route::delete('/trash/projects/{project}', [TrashController::class, 'purgeProject'])->name('trash.projects.purge');

        // M7.6 (owner decision 2026-12-02): the workspace's visible tasks, filtered — the API's task list.
        Route::get('/tasks', [TaskController::class, 'index'])->middleware('api.token')->name('tasks.index');
        Route::post('/tasks', [TaskController::class, 'store'])->middleware('idempotent')->middleware('api.token')->name('tasks.store');
        Route::post('/tasks/bulk', [TaskController::class, 'bulk'])->middleware('idempotent')->name('tasks.bulk');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->middleware('api.token')->name('tasks.show');
        Route::patch('/tasks/{task}', [TaskController::class, 'update'])->middleware('api.token')->name('tasks.update');
        // M7.2a (ADR-0027): the ordered assignee list, If-Match required.
        Route::put('/tasks/{task}/assignees', [TaskController::class, 'setAssignees'])->middleware('api.token')->name('tasks.assignees');
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->middleware('api.token')->name('tasks.destroy');
        Route::post('/tasks/{task}/restore', [TaskController::class, 'restore'])->middleware('idempotent')->middleware('api.token')->name('tasks.restore');
        Route::post('/tasks/{task}/move', [TaskController::class, 'move'])->middleware('idempotent')->middleware('api.token')->name('tasks.move');
        Route::get('/tasks/{task}/subtasks', [TaskController::class, 'subtasks'])->middleware('api.token')->name('tasks.subtasks');
        Route::get('/tasks/{task}/dependencies', [TaskController::class, 'dependencies'])->middleware('api.token')->name('tasks.dependencies');
        Route::put('/tasks/{task}/dependencies', [TaskController::class, 'setDependencies'])->middleware('api.token')->name('tasks.dependencies.set');
        Route::put('/tasks/{task}/follow', FollowController::class)->name('tasks.follow');
        Route::delete('/tasks/{task}/follow', FollowController::class)->name('tasks.unfollow');
        Route::post('/tasks/{task}/projects', [TaskController::class, 'addProject'])->middleware('idempotent')->name('tasks.projects.store');
        Route::delete('/tasks/{task}/projects/{project}', [TaskController::class, 'removeProject'])->name('tasks.projects.destroy');

        // M6.2 part A (spec 23.2): convert, approval decision, duplicate, follow-up, personal reminders.
        Route::post('/tasks/{task}/convert', [TaskLevelController::class, 'convert'])->name('tasks.convert');
        Route::post('/tasks/{task}/approval', [TaskLevelController::class, 'approval'])->name('tasks.approval');
        Route::post('/tasks/{task}/approval/ask-again', [TaskLevelController::class, 'askAgain'])->name('tasks.approval.ask-again');
        Route::post('/tasks/{task}/duplicate', [TaskLevelController::class, 'duplicate'])->middleware('idempotent')->name('tasks.duplicate');
        Route::post('/tasks/{task}/follow-up', [TaskLevelController::class, 'followUp'])->middleware('idempotent')->name('tasks.follow-up');
        Route::get('/tasks/{task}/reminders', [TaskLevelController::class, 'reminders'])->name('tasks.reminders');
        Route::post('/tasks/{task}/reminders', [TaskLevelController::class, 'remind'])->middleware('idempotent')->name('tasks.reminders.store');
        Route::patch('/tasks/{task}/reminders/{reminder}', [TaskLevelController::class, 'updateReminder'])->name('tasks.reminders.update');
        Route::delete('/tasks/{task}/reminders/{reminder}', [TaskLevelController::class, 'deleteReminder'])->name('tasks.reminders.destroy');

        // M6.4 T5: time on a task — the totals and entries, manual entries, the author's edits, the stopwatch, the CSV.
        Route::get('/tasks/{task}/time', [TimeController::class, 'show'])->name('tasks.time');
        Route::post('/tasks/{task}/time-entries', [TimeController::class, 'store'])->middleware('idempotent')->name('tasks.time.store');
        Route::patch('/tasks/{task}/time-entries/{entry}', [TimeController::class, 'update'])->name('tasks.time.update');
        Route::delete('/tasks/{task}/time-entries/{entry}', [TimeController::class, 'destroy'])->name('tasks.time.destroy');
        Route::post('/tasks/{task}/timer', [TimeController::class, 'start'])->middleware('idempotent')->name('tasks.timer.start');
        Route::post('/tasks/{task}/timer/take-over', [TimeController::class, 'takeOver'])->middleware('idempotent')->name('tasks.timer.take-over');
        Route::get('/timer', [TimeController::class, 'running'])->name('timer.show');
        Route::get('/time-entries/export', [TimeController::class, 'export'])->name('time.export');

        // M6.2 T9: task links in descriptions and comments, resolved for the viewer.
        Route::get('/task-refs', TaskRefController::class)->middleware('api.token')->name('tasks.refs');

        // M7.14 (Figma 167:26650): a Claude project link on a project or a task — link only, no outbound call.
        Route::get('/projects/{project}/claude-link', [ClaudeProjectLinkController::class, 'showProject'])->name('claude-link.project.show');
        Route::put('/projects/{project}/claude-link', [ClaudeProjectLinkController::class, 'linkProject'])->middleware('throttle:60,1,claude-link')->name('claude-link.project.link');
        Route::delete('/projects/{project}/claude-link', [ClaudeProjectLinkController::class, 'unlinkProject'])->middleware('throttle:60,1,claude-link')->name('claude-link.project.unlink');
        Route::get('/tasks/{task}/claude-link', [ClaudeProjectLinkController::class, 'showTask'])->name('claude-link.task.show');
        Route::put('/tasks/{task}/claude-link', [ClaudeProjectLinkController::class, 'linkTask'])->middleware('throttle:60,1,claude-link')->name('claude-link.task.link');
        Route::delete('/tasks/{task}/claude-link', [ClaudeProjectLinkController::class, 'unlinkTask'])->middleware('throttle:60,1,claude-link')->name('claude-link.task.unlink');

        Route::post('/quick-add/parse', [MyDayController::class, 'parse'])->name('tasks.quick-add.parse');
        Route::post('/quick-add', [MyDayController::class, 'quickAdd'])->middleware('idempotent')->name('tasks.quick-add');
        Route::put('/tasks/{task}/my-day', [MyDayController::class, 'plan'])->name('tasks.my-day.plan');
        Route::delete('/tasks/{task}/my-day', [MyDayController::class, 'unplan'])->name('tasks.my-day.unplan');
    });

// M7.13 (ADR-0026): a task copied into another of the person's workspaces. Resolved like every
// /w/{slug} route (non-member: 404), but without the request transaction: the Action reads in the
// source's scope and writes in the target's, never one transaction for both (TenantIsolationTest).
Route::prefix('/api/v1/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}', 'task' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.phased'])
    ->group(function (): void {
        Route::post('/tasks/{task}/copy-to-workspace', CopyToWorkspaceController::class)
            ->middleware(['idempotent', 'throttle:20,1,copy-to-workspace'])->name('tasks.copy-to-workspace');
    });

// The personal, cross-workspace My Day (spec 6, 5.5): RLS shows only the account's workspaces.
Route::middleware(['web', 'auth', 'throttle:600,1,api', 'workspace.personal'])->group(function (): void {
    Route::get('/api/v1/me/day', [MyDayController::class, 'show'])->name('me.day');
    Route::put('/api/v1/me/day/order', [MyDayController::class, 'order'])->name('me.day.order');
    // M6.4 T5: stop my timer wherever it runs (the topbar's ■, "a timer is running elsewhere").
    Route::post('/api/v1/me/timer/stop', [TimeController::class, 'stop'])->name('me.timer.stop');
    // M6.10 (Figma 155:26137): where my own timer runs — for "Timer running in …" and "Open it".
    Route::get('/api/v1/me/timer', [TimeController::class, 'mine'])->name('me.timer.show');
});

// spec 17 internal API, for ventHub (M5.7): a ventSSO service token with venttask.internal.read.
Route::get('/api/internal/v1/users/{sub}/today', InternalTodayController::class)
    ->where('sub', '[A-Za-z0-9-]{1,64}')
    ->middleware(['throttle:600,1', 'service.token:venttask.internal.read'])
    ->name('internal.users.today');
