<?php

namespace App\Providers;

use App\Events\InstagramMessageReceived;
use App\Models\User;
use App\Services\Instagram\InboxRealtime;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(InstagramMessageReceived::class, [InboxRealtime::class, 'message']);
        Sanctum::getAccessTokenFromRequestUsing(fn (): ?string => null);
        Gate::define('administrator', fn (User $user): bool => $user->is_active && $user->role === 'administrator');
        Gate::define('dashboard', fn (User $user): bool => $user->is_active && ($user->role === 'staff' || $user->can('administrator')));
        RateLimiter::for('login', function (Request $request): array {
            $email = $request->input('email');

            return [
                Limit::perMinute(30)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by($request->ip().':'.hash('sha256', is_string($email) ? mb_strtolower($email) : '')),
            ];
        });
    }
}
