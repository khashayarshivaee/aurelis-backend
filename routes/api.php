<?php

use App\Http\Controllers\AuthController;
use App\Http\Middleware\RequireActiveUser;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/auth')->controller(AuthController::class)->group(function (): void {
    Route::post('login', 'login')->middleware('throttle:login');
    Route::middleware(['auth:sanctum', RequireActiveUser::class])->group(function (): void {
        Route::get('me', 'me')->middleware('can:dashboard')->middleware('cache.headers:no_store');
        Route::post('logout', 'logout');
    });
});
