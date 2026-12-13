<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardOverviewController;
use App\Http\Controllers\InstagramAccountController;
use App\Http\Middleware\RequireActiveUser;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/auth')->controller(AuthController::class)->group(function (): void {
    Route::post('login', 'login')->middleware('throttle:login');
    Route::middleware(['auth:sanctum', RequireActiveUser::class])->group(function (): void {
        Route::get('me', 'me')->middleware('can:dashboard')->middleware('cache.headers:no_store');
        Route::post('logout', 'logout');
    });
});

Route::get('v1/dashboard/overview', DashboardOverviewController::class)
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard', 'cache.headers:no_store']);

Route::prefix('v1/instagram')->controller(InstagramAccountController::class)
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard', 'cache.headers:no_store'])
    ->group(function (): void {
        Route::get('status', 'status');
        Route::middleware(['can:administrator', 'throttle:5,1'])->group(function (): void {
            Route::post('discover', 'discover');
            Route::post('connect', 'connect');
            Route::post('refresh', 'refresh');
        });
    });
