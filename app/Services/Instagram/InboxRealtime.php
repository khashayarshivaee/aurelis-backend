<?php

namespace App\Services\Instagram;

use App\Events\InstagramMessageReceived;
use App\Jobs\BroadcastInstagramInbox;
use App\Models\InstagramAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

final class InboxRealtime
{
    public static function settings(InstagramAccount $account): ?array
    {
        $config = config('broadcasting.connections.reverb');
        if (! config('services.instagram.realtime.enabled') || ! $account->inboxReady() || $account->inbox_access_failed
            || ! InstagramCapabilities::allows($account, 'inbox') || blank($config['key']) || blank($config['app_id']) || blank($config['secret'])) {
            return null;
        }
        // Account rows can be reused after reconnection. Fence each channel against credential rotation.
        $epoch = substr(hash('sha256', 'inbox-channel:'.$account->inboxGeneration()), 0, 24);

        return [
            'account_id' => $account->id,
            'lifetime_seconds' => (int) config('session.lifetime') * 60,
            'channel' => "instagram.inbox.{$account->id}.$epoch",
            'key' => $config['key'],
            'host' => config('services.instagram.realtime.host'),
            'port' => config('services.instagram.realtime.port'),
            'tls' => config('services.instagram.realtime.tls'),
        ];
    }

    public function authorize(Request $request): array
    {
        $input = $request->validate(['channel_name' => 'required|string|max:150', 'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/D']]);
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        $settings = $a ? self::settings($a) : null;
        abort_unless($settings && $input['channel_name'] === 'private-'.$settings['channel'], 403);
        $driver = Broadcast::connection('reverb');
        $driver->channel($settings['channel'], fn ($user) => $user->can('dashboard') && $user->can('administrator'));

        return $driver->auth($request);
    }

    public function message(InstagramMessageReceived $event): void
    {
        $this->notify($event->accountId, $event->conversationId, 'message', $event->messageId, $event->direction);
    }

    // Only called after commit. Lost invalidations can be repaired through the REST snapshots.
    public function notify(int $accountId, int $conversationId, string $type, ?int $messageId = null, ?string $direction = null): void
    {
        if (! config('services.instagram.realtime.enabled')) {
            return;
        }
        try {
            $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->find($accountId);
            $settings = $account ? self::settings($account) : null;
            if (! $settings || ! $account->conversations()->whereKey($conversationId)->exists()) {
                return;
            }
            $data = array_filter([
                'event_id' => (string) Str::uuid(), 'type' => $type, 'account_id' => $accountId,
                'conversation_id' => $conversationId, 'message_id' => $messageId, 'direction' => $direction,
                'timestamp' => now()->toISOString(),
            ], fn ($v) => $v !== null);
            Queue::connection('redis')->pushOn('instagram-broadcasts', new BroadcastInstagramInbox($settings['channel'], $data));
        } catch (Throwable) {
            logger()->warning('Instagram inbox notification could not be queued.');
        }
    }
}
