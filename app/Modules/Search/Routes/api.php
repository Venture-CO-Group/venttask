<?php

declare(strict_types=1);

use App\Modules\Search\Http\Controllers\SearchController;
use Illuminate\Support\Facades\Route;

// ⌘K across my workspaces (personal scope): only my current memberships, checked per hit.
Route::middleware(['web', 'auth', 'throttle:search', 'workspace.personal'])
    ->get('/api/v1/search', SearchController::class)->name('search');
