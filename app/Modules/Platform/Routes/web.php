<?php

declare(strict_types=1);

use App\Modules\Platform\Http\Controllers\IntegrationStatusController;
use App\Modules\Platform\Http\Middleware\RequireOpsToken;
use Illuminate\Support\Facades\Route;

Route::get('/up/integrations', IntegrationStatusController::class)
    ->middleware(['throttle:30,1', RequireOpsToken::class])
    ->name('platform.up.integrations');
