<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardOverviewController;
use App\Http\Controllers\InstagramAccountController;
use App\Http\Controllers\InstagramAnalyticsController;
use App\Http\Controllers\InstagramMediaController;
use App\Http\Controllers\InstagramMediaProxyController;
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

Route::prefix('v1/instagram/media')->controller(InstagramMediaController::class)
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard', 'cache.headers:no_store'])
    ->group(function (): void {
        Route::get('/', 'index');
        Route::get('sync-status', 'status');
        Route::post('sync', 'sync')->middleware(['can:administrator', 'throttle:5,1,media-sync']);
        Route::get('{media}', 'show')->where('media', '[1-9][0-9]{0,31}');
    });

Route::prefix('v1/instagram/analytics')->controller(InstagramAnalyticsController::class)
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard', 'cache.headers:no_store'])
    ->group(function (): void {
        Route::get('overview', 'overview');
        Route::get('audience', 'audience');
        Route::get('content', 'content');
        Route::get('media/{media}', 'media')->where('media', '[1-9][0-9]{0,31}');
        Route::get('sync-status', 'status');
        Route::post('sync', 'sync')->middleware(['can:administrator', 'throttle:3,1,analytics-sync']);
    });

Route::prefix('v1/instagram/assets/{provider}/{account}')
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard'])
    ->where(['provider' => 'facebook|instagram', 'account' => '[1-9][0-9]{0,31}', 'media' => '[1-9][0-9]{0,31}',
        'child' => '[1-9][0-9]{0,31}', 'variant' => 'original|thumbnail', 'version' => '[a-f0-9]{16}'])
    ->group(function (): void {
        Route::get('profile/{version}', InstagramMediaProxyController::class);
        Route::get('{media}/{variant}/{version}', InstagramMediaProxyController::class);
        Route::get('{media}/children/{child}/{variant}/{version}', InstagramMediaProxyController::class);
    });
