<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CrmCustomerController;
use App\Http\Controllers\CrmFollowUpController;
use App\Http\Controllers\CrmLeadController;
use App\Http\Controllers\CrmReminderController;
use App\Http\Controllers\DashboardOverviewController;
use App\Http\Controllers\DiamondShapeController;
use App\Http\Controllers\DiamondWeightController;
use App\Http\Controllers\InboxConnectionController;
use App\Http\Controllers\InstagramAccountController;
use App\Http\Controllers\InstagramAnalyticsController;
use App\Http\Controllers\InstagramCommentController;
use App\Http\Controllers\InstagramInboxController;
use App\Http\Controllers\InstagramMediaController;
use App\Http\Controllers\InstagramMediaProxyController;
use App\Http\Controllers\InstagramWebhookController;
use App\Http\Controllers\PublishingController;
use App\Http\Controllers\UnifiedInstagramController;
use App\Http\Middleware\RequireActiveUser;
use App\Services\Instagram\CommentRealtime;
use App\Services\Instagram\InboxRealtime;
use App\Services\Instagram\ReplyMedia;
use Illuminate\Support\Facades\Route;

Route::get('v1/instagram/webhook', [InstagramWebhookController::class, 'verify']);
Route::post('v1/instagram/webhook', [InstagramWebhookController::class, 'receive']);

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
        Route::prefix('connection')->middleware(['can:administrator', 'throttle:10,1,instagram-connection'])->group(function (): void {
            foreach (['connect', 'promotion', 'verify', 'disconnect'] as $action) {
                Route::post($action, [UnifiedInstagramController::class, $action]);
            }
        });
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

Route::prefix('v1/instagram/publishing')->controller(PublishingController::class)
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard', 'cache.headers:no_store', 'throttle:150,1,studio'])
    ->group(function (): void {
        Route::get('posts', 'index');
        Route::get('posts/{post}', 'show')->whereNumber('post');
        Route::get('assets/{asset}', 'preview')->whereNumber('asset');
        Route::middleware(['can:administrator', 'throttle:40,1,studio-write'])->group(function (): void {
            Route::get('capabilities', 'capabilities')->middleware('throttle:6,1,studio-check');
            Route::post('posts', 'create');
            Route::post('posts/{post}/{action}', 'change')->whereNumber('post')->where('action', 'save|upload|order|remove|delete|schedule|publish|cancel|retry|edit');
        });
    });
Route::get('v1/instagram/delivery/{asset}/{attempt}', [PublishingController::class, 'deliver'])->whereNumber(['asset', 'attempt'])->middleware(['signed', 'throttle:120,1,studio-media'])->name('publication.file');

Route::prefix('v1/instagram/inbox')->controller(InstagramInboxController::class)
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard', 'can:administrator', 'cache.headers:no_store', 'throttle:120,1,inbox'])
    ->where(['conversation' => '[1-9][0-9]{0,17}'])->group(function (): void {
        Route::get('connection', [InboxConnectionController::class, 'show']);
        Route::prefix('connection')->middleware('throttle:6,1,inbox-credentials')->group(function (): void {
            Route::post('connect', [InboxConnectionController::class, 'connect']);
            Route::post('verify', [InboxConnectionController::class, 'verify']);
            Route::post('disconnect', [InboxConnectionController::class, 'disconnect']);
        });
        Route::post('broadcasting/auth', [InboxRealtime::class, 'authorize'])->middleware('throttle:15,1,inbox-channel');
        Route::get('conversations', 'index');
        Route::get('conversations/{conversation}', 'show');
        Route::post('conversations/{conversation}/messages', 'reply')->middleware('throttle:20,1,inbox-send');
        Route::get('conversations/{conversation}/messages', 'messages');
        Route::get('conversations/{conversation}/contact', 'contact');
        Route::get('conversations/{conversation}/media', 'media');
        Route::get('conversations/{conversation}/avatar', 'asset');
        Route::get('conversations/{conversation}/attachments/{attachment}', 'asset')->where('attachment', '[1-9][0-9]{0,17}');
        Route::post('conversations/{conversation}/accept', 'accept');
        Route::post('conversations/{conversation}/read', 'read');
        Route::get('sync-status', 'status');
        Route::post('sync', 'sync')->middleware('throttle:5,1,inbox-sync');
    });

Route::get('v1/instagram/reply-media/{name}', [ReplyMedia::class, 'download'])
    ->where('name', '[a-f0-9-]{36}\.[a-z0-9]{3,4}')->middleware('signed')->name('reply.media');

Route::prefix('v1/instagram/comments')->controller(InstagramCommentController::class)
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:dashboard', 'cache.headers:no_store', 'throttle:90,1,comments'])
    ->where(['comment' => '[1-9][0-9]{0,17}'])->group(function (): void {
        Route::get('', 'index');
        Route::get('sync-status', 'status');
        Route::post('search', 'index')->middleware('throttle:30,1,comments-search');
        Route::get('{comment}', 'show');
        Route::post('broadcasting/auth', [CommentRealtime::class, 'authorize'])->middleware('throttle:15,1,comments-channel');
        Route::middleware('can:administrator')->group(function (): void {
            Route::post('sync', 'sync')->middleware('throttle:4,1,comments-sync');
            Route::post('{comment}/read', 'read');
            Route::post('{comment}/{action}', 'action')->where('action', 'reply|hide|unhide|delete')->middleware('throttle:15,1,comments-write');
        });
    });

Route::prefix('v1/crm/customers')->controller(CrmCustomerController::class)
    ->middleware(['auth:sanctum', 'can:administrator', RequireActiveUser::class, 'cache.headers:no_store', 'throttle:120,1,crm'])
    ->where(['customer' => '[1-9][0-9]{0,17}'])->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::post('search', 'search');
        Route::get('{customer}', 'show');
        Route::patch('{customer}', 'update');
        Route::post('{customer}/archive', 'archive');
        Route::post('{customer}/restore', 'restore');
        Route::post('{customer}/sources', 'link');
    });

Route::prefix('v1/crm/leads')->controller(CrmLeadController::class)
    ->middleware(['auth:sanctum', 'can:administrator', RequireActiveUser::class, 'cache.headers:no_store', 'throttle:120,1,crm'])
    ->where(['lead' => '[1-9][0-9]{0,17}'])->group(function (): void {
        Route::get('/', 'index');
        Route::post('search', 'search');
        Route::post('/', 'store');
        Route::get('pipeline', 'pipeline');
        Route::get('assignees', 'assignees');
        Route::get('{lead}', 'show');
        Route::patch('{lead}', 'update');
        Route::post('{lead}/stage', 'stage');
        Route::post('{lead}/reopen', 'reopen');
        Route::post('{lead}/archive', 'archive');
        Route::post('{lead}/restore', 'restore');
        Route::get('{lead}/history', 'history');
    });

Route::prefix('v1/crm')->middleware(['auth:sanctum', 'can:administrator', RequireActiveUser::class, 'cache.headers:no_store', 'throttle:120,1,crm'])
    ->where(['lead' => '[1-9][0-9]{0,17}', 'reminder' => '[1-9][0-9]{0,17}'])->group(function (): void {
        Route::controller(CrmFollowUpController::class)->group(function (): void {
            Route::get('follow-ups', 'index');
            Route::get('follow-ups/counters', 'counters');
            Route::get('leads/{lead}/follow-ups/history', 'history');
            Route::post('leads/{lead}/follow-ups/schedule', 'schedule');
            Route::post('leads/{lead}/follow-ups/reschedule', 'reschedule');
            Route::post('leads/{lead}/follow-ups/complete', 'complete');
        });
        Route::prefix('reminders')->controller(CrmReminderController::class)->group(function (): void {
            Route::get('/', 'index');
            Route::get('unread-count', 'count');
            Route::get('realtime', 'realtime');
            Route::post('read', 'bulk');
            Route::post('broadcasting/auth', 'authorize')->middleware('throttle:15,1,crm-channel');
            Route::post('{reminder}/read', 'read');
        });
    });

Route::prefix('v1/jewellery')->name('jewellery.')
    ->middleware(['auth:sanctum', RequireActiveUser::class, 'can:administrator', 'cache.headers:no_store'])
    ->group(function (): void {
        Route::apiResource('diamond-shapes', DiamondShapeController::class)->only(['index', 'store', 'update'])->parameters(['diamond-shapes' => 'shape'])->names('shapes');
        Route::apiResource('diamond-weights', DiamondWeightController::class)->only(['index', 'store', 'update'])->parameters(['diamond-weights' => 'weight'])->names('weights');
        Route::get('diamond-shapes/{shape}/weights', [DiamondShapeController::class, 'weights']);
        Route::put('diamond-shapes/{shape}/weights', [DiamondShapeController::class, 'updateWeights'])->name('weights.replace');
    });
