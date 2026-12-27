<?php

namespace App\Services\Instagram;

use App\Jobs\BroadcastInstagramInbox;
use App\Models\InstagramAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

final class CommentRealtime
{
    public static function epoch(InstagramAccount $a): string
    {
        return substr(hash('sha256', 'comments:'.InstagramCredentials::generation($a)), 0, 24);
    }

    public static function settings(InstagramAccount $a): ?array
    {
        $config = config('broadcasting.connections.reverb');
        if (! config('services.instagram.realtime.enabled') || ! $a->unified_login || ! InstagramCapabilities::allows($a, 'comments')
            || blank($config['key']) || blank($config['app_id']) || blank($config['secret'])) {
            return null;
        }

        return ['account_id' => $a->id, 'channel' => 'instagram.comments.'.$a->id.'.'.self::epoch($a),
            'lifetime_seconds' => (int) config('session.lifetime') * 60, 'key' => $config['key'],
            'host' => config('services.instagram.realtime.host'), 'port' => config('services.instagram.realtime.port'), 'tls' => config('services.instagram.realtime.tls')];
    }

    public function authorize(Request $request): array
    {
        $data = $request->validate(['channel_name' => 'required|string|max:150', 'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/D']]);
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        $settings = $a ? self::settings($a) : null;
        abort_unless($settings && $data['channel_name'] === 'private-'.$settings['channel'], 403);
        $driver = Broadcast::connection('reverb');
        $driver->channel($settings['channel'], fn ($user) => $user->can('dashboard'));

        return $driver->auth($request);
    }

    public static function notify(InstagramAccount $a, string $type): void
    {
        $settings = self::settings($a);
        if (! $settings) {
            return;
        }
        DB::afterCommit(function () use ($settings, $type) {
            try {
                Queue::connection('redis')->pushOn('instagram-broadcasts', new BroadcastInstagramInbox($settings['channel'], [
                    'event_id' => (string) Str::uuid(), 'account_id' => $settings['account_id'], 'type' => $type,
                ]));
            } catch (Throwable) {
                logger()->warning('Comment invalidation could not be queued.');
            }
        });
    }
}
