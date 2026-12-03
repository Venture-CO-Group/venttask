<?php

declare(strict_types=1);

use App\Modules\Tasks\Http\Controllers\AiSettingsController;
use App\Modules\Tasks\Http\Controllers\AutomationsPageController;
use App\Modules\Tasks\Http\Controllers\CalendarFeedController;
use App\Modules\Tasks\Http\Controllers\DashboardController;
use App\Modules\Tasks\Http\Controllers\FocusPageController;
use App\Modules\Tasks\Http\Controllers\InboundMailWebhookController;
use App\Modules\Tasks\Http\Controllers\PublicBoardController;
use App\Modules\Tasks\Http\Controllers\PublicFormController;
use App\Modules\Tasks\Http\Controllers\TrashController;
use App\Modules\Tasks\Http\Controllers\WorkloadController;
use Illuminate\Support\Facades\Route;

// Workspace-scoped pages (walked by TenantIsolationTest).
Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/settings/trash', [TrashController::class, 'page'])->name('trash.page');
        // Extra 7: Workspace settings → AI (the assistant's switch and its quotas).
        Route::get('/settings/ai', [AiSettingsController::class, 'page'])->name('ai-settings.page');
        // M6.3 N8, N9: workspace-level Workload and Dashboard (with a project filter).
        Route::get('/workload', [WorkloadController::class, 'page'])->name('workload.page');
        Route::get('/dashboard', [DashboardController::class, 'page'])->name('dashboard.page');
        // M6.4 U7: focus mode (F, or the My Day header button).
        Route::get('/focus', FocusPageController::class)->name('focus.page');
        // M7.8 (ADR-0022): a project's automations — who sees the project reads them, its admin manages.
        Route::get('/p/{project}/automations', AutomationsPageController::class)->where('project', '[0-9A-HJKMNP-TV-Z]{26}')->name('automations.page');
    });

/*
 * M6.6 E3: the public form page — deliberately outside the web group: no session, no cookie of ours,
 * no CSRF (anyone with the link may answer). Page loads are throttled per address (every token
 * tried counts); responses and upload completions have their own limits in SubmitForm.
 */
Route::prefix('/f/{token}')
    ->where(['token' => '[A-Za-z0-9_-]{1,64}', 'file' => '[0-9A-HJKMNP-TV-Z]{26}'])
    ->group(function (): void {
        Route::get('/', [PublicFormController::class, 'show'])->middleware('throttle:60,1,forms')->name('forms.public');
        Route::post('/', [PublicFormController::class, 'submit'])->middleware('throttle:60,1,forms')->name('forms.public.submit');
        Route::post('/files/{file}/complete', [PublicFormController::class, 'complete'])->middleware('throttle:60,1,forms')->name('forms.public.complete');
    });

/*
 * M7.9 (ADR-0023): the read-only public board — outside the web group like /f/: no session, no cookie
 * of ours. Every request from an address counts, whatever token it tries (no enumeration).
 */
Route::get('/b/{token}', PublicBoardController::class)
    ->where('token', '[A-Za-z0-9_-]{1,64}')->middleware('throttle:60,1,boards')->name('boards.public');

/*
 * M6.8 I1: the personal calendar feed — outside the web group (no session, no cookie of ours: calendar
 * clients poll it). Every request from an address counts, whatever token it tries (no enumeration).
 */
Route::get('/ics/u/{token}.ics', CalendarFeedController::class)
    ->where('token', '[A-Za-z0-9_-]{1,64}')->middleware('throttle:60,1,ics')->name('ics.feed');

// M6.8 I2: ventMail's signed inbound webhook (HMAC over "<t>.<raw body>"; 404 until ventMail routes the domain).
Route::post('/hooks/ventmail/inbound', InboundMailWebhookController::class)->middleware('throttle:120,1,inbound')->name('hooks.ventmail.inbound');
