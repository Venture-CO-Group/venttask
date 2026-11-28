<?php

declare(strict_types=1);

use App\Modules\Accounts\Http\Controllers\ProfileController;
use App\Modules\Accounts\Http\Controllers\VentSsoController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->group(function (): void {
    Route::middleware(['guest', 'throttle:30,1,sign-in'])->group(function (): void {
        Route::get('/auth/redirect', [VentSsoController::class, 'redirect'])->name('login');
        Route::get('/auth/callback', [VentSsoController::class, 'callback'])->name('auth.callback');
    });

    Route::post('/auth/logout', [VentSsoController::class, 'logout'])->middleware('auth')->name('logout');
    Route::get('/signed-out', [VentSsoController::class, 'signedOut'])->name('signed-out');

    Route::patch('/me/profile', [ProfileController::class, 'update'])->middleware(['auth', 'throttle:30,1,profile'])->name('me.profile.update');
});
