<?php

declare(strict_types=1);

use App\Modules\Export\Http\Controllers\ExportController;
use Illuminate\Support\Facades\Route;

Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/settings/import-export', [ExportController::class, 'page'])->name('import-export.page');
        // M6.10 extra 4 (Figma 156:26226): "Printable (PDF)" — the project laid out for the browser's print / save as PDF.
        Route::get('/p/{project}/print', [ExportController::class, 'printable'])->where('project', '[0-9A-HJKMNP-TV-Z]{26}')->middleware('throttle:30,1,project-export')->name('projects.print');
        // M6.10 extra 4: the signed, personal, 24 h link of a large project export (an attachment download).
        Route::get('/exports/{export}/file', [ExportController::class, 'file'])->where('export', '[0-9A-HJKMNP-TV-Z]{26}')->middleware('throttle:60,1,export-file')->name('exports.file');
    });
