<?php

declare(strict_types=1);

use App\Modules\Export\Http\Controllers\ExportController;
use Illuminate\Support\Facades\Route;

Route::prefix('/w/{slug}')
    ->where(['slug' => '[a-z0-9-]{1,64}'])
    ->middleware(['web', 'auth', 'workspace.scoped'])
    ->group(function (): void {
        Route::get('/settings/import-export', [ExportController::class, 'page'])->name('import-export.page');
    });
