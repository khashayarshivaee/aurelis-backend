<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Instagram\InboxRealtime;
use App\Services\Instagram\InboxStore;
use App\Services\Instagram\InboxSync;
use App\Services\Instagram\InstagramWebhooks;
use App\Services\Instagram\MessagingClient;
use App\Services\Instagram\VerificationFailed;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class InstagramInboxReconcile extends Command
{
    protected $signature = 'instagram:inbox-reconcile {--apply} {--recent} {--resume} {--limit=50} {--conversation= : Local conversation ID}';

    protected $description = 'Compare accessible Instagram messages, optionally importing missing records';

    private const MAX_ATTEMPTS = 3;

    private array $counts;

    private ?int $changed;

    private string $generation;

    private function account(bool $lock = false): InstagramAccount
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if (! InstagramWebhooks::connected($a) || $a->inboxGeneration() !== $this->generation) {
            throw new RuntimeException('obsolete');
        }

        return $a;
    }

    public function handle(MessagingClient $client, InboxStore $store, InboxSync $sync): int
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        $id = $this->option('conversation');
        $recent = $this->option('recent');
        $apply = $this->option('apply');
        $limit = $this->option('limit');
        if (! InstagramWebhooks::connected($a)) {
            $this->error('stop: connection_unavailable');

            return self::FAILURE;
        }
        if (! ctype_digit((string) $limit) || $limit < 1 || $limit > 200
            || ($id !== null && ($recent || ! ctype_digit($id) || ! $a->conversations()->whereKey($id)->exists()))) {
            $this->error('Check Unified Login, local conversation ID and limit (1–200).');

            return self::FAILURE;
        }
        $this->generation = $a->inboxGeneration();
        $key = 'inbox:reconcile:'.$this->generation.':'.($recent ? 'recent' : ($id ?? 'all'));
        if (! $apply) {
            $key .= ':preview';
        }
        $lock = Cache::lock('inbox:reconcile:'.$a->inboxScope(), 600);
        if (! $lock->get()) {
            $this->warn('Recovery already running.');

            return self::FAILURE;
        }
        $this->changed = null;
        $this->counts = array_fill_keys(['examined', 'matched', 'missing_conversations', 'missing_messages', 'recovered_conversations', 'recovered_messages', 'existing_messages', 'unresolved', 'provider_failures', 'window_limited'], 0);
        $this->line($apply ? 'Apply' : 'Dry run');
        $done = false;
        $failed = false;
        $state = [];
        try {
            $cooldown = Cache::has($this->generation.':cooldown');
            if ($cooldown || in_array($sync->status($a)['state'], ['queued', 'running'], true)) {
                $this->warn($cooldown ? 'stop: cooldown' : 'stop: sync_busy');

                return self::FAILURE;
            }
            $saved = $this->option('resume') ? Cache::get($key) : null;
            $state = $saved ? Crypt::decrypt($saved) : [
                'after' => null, 'pages' => [], 'pending' => [], 'seen' => [], 'started' => now()->timestamp,
                'since' => max(now()->subHours(2)->timestamp, Cache::get($key.':success', now()->subMinutes(15)->timestamp) - 300),
            ];
            $state += ['deferred' => [], 'invalid' => 0, 'exhausted' => 0];
            $consecutive = 0;
            $client = $client->bounded($recent ? max(3, min(30, config('services.instagram.recovery.requests'))) : 60);
            $client->verify($this->account());
            while ($this->counts['examined'] < $limit) {
                if (! $state['pending']) {
                    if ($state['pages'] && ($state['after'] === null || ($recent && count($state['pages']) >= 2))) {
                        $done = true;
                        break;
                    }
                    if (count($state['pages']) >= 500 || isset($state['pages'][$state['after']])) {
                        throw new RuntimeException('invalid_page');
                    }
                    $a = $this->account();
                    if ($id !== null) {
                        $rows = [$client->conversation($a, $a->conversations()->findOrFail($id)->external_id)];
                        $next = null;
                    } else {
                        [$rows, $next] = $client->conversations($a, $state['after']);
                    }
                    // Always revisit the head. Rotate one additional page so recent work
                    // can be found even if the provider does not sort by updated_time.
                    if ($recent && ! $state['pages'] && $next !== null && ($cursor = Cache::get($key.':rotation'))) {
                        $next = Crypt::decryptString($cursor);
                    }
                    $state['pages'][$state['after']] = true;
                    if ($next !== null && isset($state['pages'][$next])) {
                        throw new RuntimeException('invalid_page');
                    }
                    $state['after'] = $next;
                    foreach ($rows as $row) {
                        if (! is_string($row['id'] ?? null)) {
                            $state['pending'][] = [];

                            continue;
                        }
                        $hash = hash('sha256', $row['id']);
                        if (! isset($state['seen'][$hash])) {
                            $state['pending'][] = array_intersect_key($row, array_flip(['id', 'participants', 'updated_time']));
                            $state['seen'][$hash] = true;
                        }
                    }
                    $this->checkpoint($key, $state);
                    if (! $state['pending']) {
                        continue;
                    }
                }
                $row = $state['pending'][0];
                $stop = false;
                $this->counts['examined']++;
                try {
                    MessagingClient::identifier($row['id'] ?? null);
                    $updated = $store->time($row['updated_time'] ?? null);
                    if ($recent && ! isset($row['attempts']) && $updated->timestamp < $state['started'] - 7200) {
                        $this->counts['examined']--;
                        array_shift($state['pending']);

                        continue;
                    }
                    $a = $this->account();
                    $peer = $store->participant($a, $row)['id'];
                    $thread = $a->conversations()->where('external_hash', hash('sha256', $row['id']))->first();
                    if ($thread && $thread->contact->participant_id !== $peer) {
                        throw new RuntimeException('invalid_participants');
                    }
                    $this->counts[$thread ? 'matched' : 'missing_conversations']++;
                    // Recheck the overlap even when Graph has not advanced updated_time.
                    $snapshot = $key.':checked:'.hash('sha256', $row['id']);
                    if (isset($row['attempts']) || ! $recent || ! $thread || isset($state['messages']) || $updated->timestamp >= $state['since']
                        || Cache::get($snapshot) !== $updated->timestamp) {
                        $this->messages($client, $store, $row, $state, $key, $recent);
                        if ($recent && $apply) {
                            Cache::put($snapshot, $updated->timestamp, 1800);
                        }
                        $consecutive = 0;
                    }
                } catch (RuntimeException|InvalidFormatException $e) {
                    $reason = $this->category($e, true);
                    if (! in_array($reason, ['invalid_data', 'invalid_message_page', 'message_cursor_stalled', 'incomplete_response', 'conversation_rejected', 'provider_unavailable'], true)) {
                        throw $e;
                    }
                    $this->account();
                    $this->record($reason);
                    $this->counts['unresolved']++;
                    if ($reason === 'invalid_data') {
                        $state['invalid']++;
                    } else {
                        $this->deferConversation($state, $row, $reason);
                        $stop = ++$consecutive >= 3 || $reason === 'provider_unavailable';
                        if ($e instanceof VerificationFailed && $e->retryAfter) {
                            Cache::put($this->generation.':cooldown', true, $e->retryAfter);
                            $stop = true;
                        }
                    }
                }
                array_shift($state['pending']);
                unset($state['messages']);
                $this->checkpoint($key, $state);
                if ($stop) {
                    $this->warn('stop: provider_circuit_open');
                    break;
                }
            }
            $done = $done || (! $state['pending'] && ($state['after'] === null || ($recent && count($state['pages']) >= 2)));
            $this->account();
            if ($done && $state['deferred']) {
                // A new invocation gets a fresh request budget. Never retry in the same pass.
                $state['pending'] = $state['deferred'];
                $state['deferred'] = [];
                $this->checkpoint($key, $state);
            } elseif ($done && ($apply || $this->option('resume'))) {
                Cache::forget($key);
                if ($recent && $apply) {
                    if (! $state['invalid'] && ! $state['exhausted']) {
                        Cache::put($key.':success', $state['started'], 86400);
                    }
                    if ($state['after'] === null) {
                        Cache::forget($key.':rotation');
                    } else {
                        Cache::put($key.':rotation', Crypt::encryptString($state['after']), 7200);
                    }
                }
            }
        } catch (Throwable $e) {
            $reason = $this->category($e);
            $failed = $reason !== 'request_budget';
            $this->record($reason);
            $this->warn('stop: '.$reason);
            if ($e instanceof VerificationFailed && $e->retryAfter) {
                Cache::put($this->generation.':cooldown', true, $e->retryAfter);
            }
        } finally {
            $lock->release();
            if ($this->changed !== null) {
                $threadId = $this->changed;
                DB::afterCommit(fn () => app(InboxRealtime::class)->notify($a->id, $threadId, 'recovery'));
            }
        }
        foreach ($this->counts as $name => $value) {
            $this->line("$name: $value");
        }
        $remaining = [...($state['pending'] ?? []), ...($state['deferred'] ?? [])];
        $retry = count(array_filter($remaining, fn ($row) => isset($row['attempts'])));
        $outstanding = $retry + ($state['invalid'] ?? 0) + ($state['exhausted'] ?? 0);
        $this->line('deferred: '.$retry);
        $this->line('exhausted: '.($state['exhausted'] ?? 0));
        $this->line('outstanding: '.$outstanding);
        $this->line('remaining: '.($failed && ! $remaining ? 'unknown' : count($remaining).(isset($state['after']) && ! $done ? ' plus further pages' : '')));
        $this->line('scan: '.match (true) {
            $failed || ! $done => 'incomplete',
            $outstanding > 0 => 'partial with unresolved conversations',
            $recent => 'recent window only',
            default => 'complete within accessible window',
        });

        return $failed || $outstanding > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function deferConversation(array &$state, array $row, string $reason): void
    {
        $row['attempts'] = ($row['attempts'] ?? 0) + 1;
        if ($row['attempts'] >= self::MAX_ATTEMPTS) {
            $state['exhausted']++;

            return;
        }

        // A malformed cursor cannot be replayed safely. Restart only that conversation.
        if (in_array($reason, ['invalid_message_page', 'message_cursor_stalled'], true)) {
            unset($row['progress']);
        } else {
            $row['progress'] = $state['messages'] ?? $row['progress'] ?? null;
        }
        $state['deferred'][] = $row;
    }

    private function category(Throwable $error, bool $conversation = false): string
    {
        if ($error instanceof VerificationFailed) {
            return match ($error->reason) {
                'budget' => 'request_budget',
                'token_rejected' => 'authentication_failed',
                'permission_denied' => 'permission_denied',
                'rate_limited' => 'rate_limited',
                'account_mismatch' => 'account_mismatch',
                'provider_rejected' => $conversation ? 'conversation_rejected' : 'provider_rejected',
                'unavailable' => 'provider_unavailable',
                default => 'unexpected_failure',
            };
        }
        if ($error instanceof InvalidFormatException) {
            return 'invalid_data';
        }

        return match ($error->getMessage()) {
            'invalid_identifier', 'invalid_timestamp', 'invalid_participants' => 'invalid_data',
            'invalid_page' => match (true) {
                ! $conversation => 'invalid_conversation_page',
                $error->getCode() === MessagingClient::REPEATED_CURSOR => 'message_cursor_stalled',
                default => 'invalid_message_page',
            },
            'incomplete' => 'incomplete_response',
            'unavailable' => 'provider_unavailable',
            'obsolete' => 'generation_changed',
            'account_changed', 'disconnected' => 'account_mismatch',
            default => 'unexpected_failure',
        };
    }

    private function record(string $reason): void
    {
        $this->counts[$reason] = ($this->counts[$reason] ?? 0) + 1;
        if (! in_array($reason, ['invalid_data', 'request_budget', 'generation_changed', 'unexpected_failure'], true)) {
            $this->counts['provider_failures']++;
        }
    }

    private function checkpoint(string $key, array $state): void
    {
        if ($this->option('apply') || $this->option('resume')) {
            Cache::put($key, Crypt::encrypt($state), $this->option('recent') ? 7200 : 86400);
        }
    }

    private function messages(MessagingClient $client, InboxStore $store, array $row, array &$state, string $key, bool $recent): void
    {
        $progress = $state['messages'] ?? $row['progress'] ?? ['after' => null, 'ids' => [], 'pages' => []];
        do {
            $a = $this->account();
            $cursor = $progress['after'];
            if (isset($progress['pages'][$cursor])) {
                throw new RuntimeException('invalid_page', MessagingClient::REPEATED_CURSOR);
            }
            [$items,$next] = $client->messagePage($a, $row['id'], $cursor, 20 - count($progress['ids']));
            $progress['pages'][$cursor] = true;
            $messages = [];
            $peer = $store->participant($a, $row)['id'];
            foreach ($items as $item) {
                if (! is_array($item) || ! is_array($item['to']['data'] ?? null)) {
                    throw new RuntimeException('invalid_participants');
                }
                $store->incoming($a, $peer, $item);
                $store->time($item['created_time'] ?? null);
                $hash = hash('sha256', MessagingClient::identifier($item['id'] ?? null));
                if (! isset($progress['ids'][$hash])) {
                    $messages[$hash] = $item;
                    $progress['ids'][$hash] = true;
                }
            }
            if ($next !== null && (! $messages || isset($progress['pages'][$next]))) {
                throw new RuntimeException('invalid_page', MessagingClient::REPEATED_CURSOR);
            }
            $this->compare($store, $row, $messages, $recent ? $state['since'] : null);
            $progress['after'] = $next;
            if ($next === null) {
                break;
            }
            if (count($progress['ids']) === 20) {
                $this->counts['window_limited']++;
                break;
            }
            $state['messages'] = $progress;
            $this->checkpoint($key, $state);
        } while (true);
    }

    private function compare(InboxStore $store, array $row, array $messages, ?int $liveSince): void
    {
        $apply = $this->option('apply');
        [$existing,$inserted,$created,$id] = DB::transaction(function () use ($store, $row, $messages, $liveSince, $apply) {
            $a = $this->account($apply);
            $query = $a->conversations()->where('external_hash', hash('sha256', $row['id']));
            $thread = $query->first();
            $existing = $thread?->messages()->whereIn('external_hash', array_keys($messages))->count() ?? 0;
            if (! $apply || ($thread && $existing === count($messages))) {
                return [$existing, 0, false, null];
            }
            $inserted = $store->save($a, $row, [], array_reverse(array_values($messages)), recovery: true, liveSince: $liveSince);

            return [$existing, $inserted, ! $thread, $query->value('id')];
        }, 3);
        $this->counts['existing_messages'] += $existing;
        $this->counts['missing_messages'] += count($messages) - $existing;
        $this->counts['recovered_messages'] += $inserted;
        $this->counts['recovered_conversations'] += (int) $created;
        $this->changed ??= $id;
    }
}
