<?php

namespace App\Services\Instagram;

use App\Jobs\ProcessInstagramWebhook;
use App\Models\InstagramAccount;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

use function Illuminate\Support\defer;

final class InstagramWebhooks
{
    private const LIMIT = 10;

    public function __construct(private WebhookMessage $messages) {}

    public static function configured(): bool
    {
        $config = config('services.instagram.webhook');

        return $config['enabled'] && is_string($config['secret']) && filled($config['secret'])
            && is_string($config['verify_token']) && filled($config['verify_token']);
    }

    private function events(): Builder
    {
        return DB::table('instagram_webhook_events');
    }

    public static function connected(?InstagramAccount $a): bool
    {
        return $a && $a->unified_login && $a->inbox_provider === 'unified' && $a->inboxReady()
            && ! $a->inbox_access_failed && InstagramCapabilities::states($a)['inbox'] === 'available'
            && preg_match('/^[1-9]\d{0,31}$/D', $a->instagram_user_id ?? '');
    }

    public function accept(#[\SensitiveParameter] array $entries): bool
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        $rows = [];
        $active = $a && $a->unified_login && $a->inbox_provider === 'unified' && $a->status !== 'disconnected';
        foreach ($entries as $entry) {
            if (! is_array($entry) || ! (is_string($entry['id'] ?? null) || is_int($entry['id'] ?? null)) || (! isset($entry['messaging']) && ! isset($entry['changes']))) {
                return false;
            }
            foreach (['messaging', 'changes'] as $group) {
                $items = $entry[$group] ?? [];
                if (! is_array($items) || ! array_is_list($items)) {
                    return false;
                }
                foreach ($items as $item) {
                    if (! is_array($item) || array_is_list($item)) {
                        return false;
                    }
                    if ((! $active && ! ($a && $group === 'changes' && ($item['field'] ?? null) === 'comments' && CommentImport::available($a))) || (string) $entry['id'] !== $a->instagram_user_id) {
                        continue;
                    }
                    $row = $this->normalize($a, $item, $group, $entry['time'] ?? null);
                    if ($row) {
                        $rows[$row['dedup_key']] = $row;
                    }
                    if (count($rows) > 1000) {
                        return false;
                    }
                }
            }
        }
        if (! $rows) {
            return true;
        }

        // A unique key arbitrates concurrent deliveries. Never overwrite an earlier lease or terminal state.
        DB::transaction(function () use ($rows) {
            foreach (array_chunk($rows, 100) as $chunk) {
                $this->events()->upsert($chunk, ['dedup_key'], ['dedup_key']);
            }
        }, 3);
        // Release the provider HTTP request before making Redis calls. Only hashes cross this boundary.
        $keys = array_keys($rows);
        defer(function () use ($keys) {
            try {
                $this->dispatch($keys);
            } catch (Throwable) {
                // Committed rows remain recoverable by the scheduler even if Redis is down.
            }
        });

        return true;
    }

    private function timestamp(mixed $value): ?CarbonImmutable
    {
        if (! (is_int($value) || is_string($value)) || ! preg_match('/^\d{10}(?:\d{3})?$/D', (string) $value)) {
            return null;
        }
        $time = strlen((string) $value) === 13 ? CarbonImmutable::createFromTimestampMsUTC($value) : CarbonImmutable::createFromTimestampUTC($value);

        return $time->gt(now()->addMinutes(5)) ? null : $time;
    }

    // Object member order can vary between deliveries. Array order and action timestamps matter.
    private function canonical(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values, SORT_STRING);
        }
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->canonical($value);
            }
        }

        return $values;
    }

    private function normalize(InstagramAccount $a, #[\SensitiveParameter] array $item, string $group, mixed $time): ?array
    {
        $type = match (true) {
            $group === 'changes' => in_array($item['field'] ?? null, ['comments', 'mentions'], true) ? $item['field'] : 'other',
            isset($item['reaction']) => 'message_reactions',
            isset($item['read']) => 'messaging_seen',
            isset($item['postback']) => 'messaging_postbacks',
            isset($item['message']) => 'messages',
            default => 'other',
        };
        $at = $this->timestamp($item['timestamp'] ?? $time);
        $payload = null;
        $identity = [$type, $item, $item['timestamp'] ?? $time];
        if ($type === 'comments' && CommentImport::available($a)) {
            $value = $item['value'] ?? null;
            if (is_array($value) && is_string($value['id'] ?? null) && preg_match('/^[1-9][0-9]{0,31}$/D', $value['id'])) {
                $identity = [$type, InstagramCredentials::generation($a), $value['id']];
                $payload = Crypt::encryptString(json_encode(array_intersect_key($value, array_flip(['id', 'parent_id', 'media', 'text', 'from', 'timestamp'])), JSON_THROW_ON_ERROR));
            }
        }
        if ($type === 'messages') {
            $from = $item['sender']['id'] ?? null;
            $to = $item['recipient']['id'] ?? null;
            $out = $from === $a->instagram_user_id;
            $peer = $out ? $to : $from;
            $m = $item['message'];
            if (! is_array($m) || ! is_string($peer) || ! preg_match('/^[1-9]\d{0,31}$/D', $peer)
                || $peer === $a->instagram_user_id || (! $out && $to !== $a->instagram_user_id)
                || (! $out && ! empty($m['is_echo'])) || ! empty($m['is_self'])) {
                return null;
            }
            if (! empty($m['is_deleted'])) {
                $type = 'deleted';
            } else {
                $at = $this->timestamp($item['timestamp'] ?? null);
                if (! $at || ! is_string($m['mid'] ?? null) || $m['mid'] === '' || strlen($m['mid']) > 2048
                    || (isset($m['attachments']) && (! is_array($m['attachments']) || ! array_is_list($m['attachments']) || count($m['attachments']) > 100))
                    || (isset($m['text']) && ! is_string($m['text']))) {
                    $type = 'invalid';
                } else {
                    $identity = [$type, $m['mid']];
                    $payload = Crypt::encryptString(json_encode([
                        'peer' => $peer,
                        'out' => $out,
                        'message' => array_intersect_key($m, array_flip(['mid', 'text', 'attachments', 'is_unsupported', 'reply_to'])),
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                }
            }
        }

        return [
            'instagram_account_id' => $a->id, 'generation' => $type === 'comments' ? InstagramCredentials::generation($a) : $a->inboxGeneration(),
            'dedup_key' => hash('sha256', $a->inboxScope().json_encode($this->canonical($identity), JSON_THROW_ON_ERROR)),
            'type' => $type, 'provider_at' => $at?->format('Y-m-d H:i:s.v'), 'payload' => $payload,
            'status' => $payload ? 'pending' : ($type === 'invalid' ? 'failed' : 'ignored'),
            'error' => $type === 'invalid' ? 'invalid_message' : null,
            'received_at' => now(), 'processed_at' => $payload ? null : now(), 'available_at' => $payload ? now() : null,
        ];
    }

    private function dispatch(?array $keys = null): void
    {
        if (! self::configured() || ! in_array(config('queue.default'), ['database', 'redis'], true)) {
            return;
        }
        $due = $this->events()->where('status', 'pending')->where('available_at', '<=', now());
        if ($keys !== null) {
            $due->whereIn('dedup_key', $keys);
        }
        foreach ($due->orderBy('available_at')->limit(100)->get(['id', 'type']) as $dueEvent) {
            $id = $dueEvent->id;
            $row = $this->events()->where('id', $id)->where('status', 'pending');
            if (! (clone $row)->where('available_at', '<=', now())->update(['status' => 'queued', 'available_at' => now()->addMinutes(5)])) {
                continue;
            }
            try {
                Queue::pushOn($dueEvent->type === 'comments' ? 'instagram-comments' : config('services.instagram.webhook.queue'), new ProcessInstagramWebhook($id));
            } catch (Throwable) {
                $this->events()->where('id', $id)->where('status', 'queued')->update(['status' => 'pending', 'error' => 'dispatch', 'available_at' => now()->addMinute()]);
                break;
            }
        }
    }

    public function recover(): void
    {
        $this->events()->whereIn('status', ['processing', 'queued'])->where('available_at', '<=', now())->where('attempts', '<', self::LIMIT)
            ->update(['status' => 'pending', 'error' => 'stale']);
        $this->events()->whereIn('status', ['pending', 'queued', 'processing'])->where(function ($q) {
            $q->where('received_at', '<', now()->subDay())->orWhere(fn ($q) => $q->where('attempts', '>=', self::LIMIT)->where('available_at', '<=', now()));
        })->update(['status' => 'failed', 'error' => 'expired', 'payload' => null, 'processed_at' => now()]);
        $this->dispatch();
    }

    public function cleanup(): void
    {
        $this->events()->where('received_at', '<', now()->subDays(30))->select('id')->chunkById(1000, function ($batch) {
            $this->events()->whereIn('id', $batch->pluck('id'))->delete();
        });
    }

    private function account(object $event, bool $lock = false): InstagramAccount
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->when($lock, fn ($q) => $q->lockForUpdate())->find($event->instagram_account_id);
        if ($event->type === 'comments') {
            if (! self::configured() || ! $a || ! CommentImport::available($a) || InstagramCredentials::generation($a) !== $event->generation) {
                throw new VerificationFailed('account_mismatch', 'Connection changed.');
            }

            return $a;
        }
        if (! self::configured() || ! $a || $a->status === 'disconnected' || $a->inboxGeneration() !== $event->generation) {
            throw new VerificationFailed('account_mismatch', 'Connection changed.');
        }
        InstagramCredentials::token($a, 'inbox');
        if (! self::connected($a)) {
            throw new VerificationFailed('permission_denied', 'Check messaging access.');
        }

        return $a;
    }

    public function process(int $id): void
    {
        if (! self::configured()) {
            return;
        }
        $row = $this->events()->where('id', $id);
        // The attempt number fences a timed-out worker after the scheduler reclaims its lease.
        $event = DB::transaction(function () use ($row) {
            $event = (clone $row)->lockForUpdate()->first();
            if (! $event || $event->status !== 'queued' || $event->attempts >= self::LIMIT) {
                return null;
            }
            (clone $row)->update(['status' => 'processing', 'attempts' => ++$event->attempts, 'available_at' => now()->addMinutes(2)]);

            return $event;
        });
        if (! $event) {
            return;
        }
        $lease = $row->where('status', 'processing')->where('attempts', $event->attempts);
        try {
            if (CarbonImmutable::parse($event->received_at)->lte(now()->subDay())) {
                throw new VerificationFailed('expired', 'Retention expired.');
            }
            $account = $this->account($event);
            $payload = json_decode(Crypt::decryptString($event->payload), true, 40, JSON_THROW_ON_ERROR);
            $conversation = $event->type === 'comments'
                ? app(CommentImport::class)->webhook($account, $payload, $event->provider_at ? CarbonImmutable::parse($event->provider_at, 'UTC')->timestamp : 0)
                : $this->messages->resolve($account, $payload['peer']);
            DB::transaction(function () use ($event, $payload, $conversation, $lease) {
                $account = $this->account($event, true);
                if (! (clone $lease)->lockForUpdate()->first()) {
                    return;
                }
                if ($event->type === 'comments') {
                    app(CommentImport::class)->persist($account, $conversation[0], $conversation[1], true, true);
                } else {
                    $this->messages->save($account, $conversation, $payload, CarbonImmutable::parse($event->provider_at, 'UTC'));
                }
                (clone $lease)->update(['status' => 'processed', 'processed_at' => now(), 'error' => null, 'payload' => null, 'available_at' => null]);
            }, 3);
        } catch (Throwable $e) {
            $reason = match (true) {
                $event->type === 'comments' && in_array($e->getMessage(), ['invalid_comment', 'invalid_target', 'invalid_parent', 'invalid_identifier', 'parent_changed', 'invalid_field'], true) => 'invalid_comment',
                $e instanceof VerificationFailed => $e->reason,
                $e instanceof DecryptException, $e instanceof \JsonException => 'invalid_message',
                $e->getMessage() === 'account_changed' => 'account_mismatch',
                $e->getMessage() === 'invalid_page' => 'unresolved',
                in_array($e->getMessage(), ['unavailable', 'incomplete'], true) => 'unavailable',
                $e->getMessage() === 'invalid_identifier' => 'invalid_message',
                default => 'temporary',
            };
            $retryable = in_array($reason, ['temporary', 'rate_limited', 'unavailable', 'no_match', 'unresolved', 'ambiguous', 'token_rejected', 'permission_denied'], true);
            $retry = $retryable && $event->attempts < self::LIMIT;
            $wait = $e instanceof VerificationFailed ? ($e->retryAfter ?? 0) : 0;
            $delay = max(min(7200, 30 * 2 ** ($event->attempts - 1)) + random_int(0, 15), $wait);
            if ($wait > 0) {
                Cache::put($event->generation.':cooldown', true, $wait);
            }
            if ($retryable && ! $retry) {
                $reason = 'exhausted:'.$reason;
            }
            $lease->update(['status' => $retry ? 'pending' : 'failed', 'error' => $reason,
                'available_at' => $retry ? now()->addSeconds(min(86400, $delay)) : null,
                'processed_at' => $retry ? null : now(), 'payload' => $retry ? $event->payload : null]);
        }
    }
}
