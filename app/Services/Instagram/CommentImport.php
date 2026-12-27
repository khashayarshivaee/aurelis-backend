<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use App\Models\InstagramComment;
use App\Models\InstagramMedia;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CommentImport
{
    public function __construct(private MetaClient $client) {}

    private const FIELDS = 'id,text,username,timestamp,from,like_count,hidden';

    public static function available(InstagramAccount $a): bool
    {
        return $a->unified_login && $a->connectionStatus() === 'connected' && InstagramCapabilities::allows($a, 'comments')
            && filled($a->getRawOriginal('inbox_access_token')) && config('services.instagram.version') === 'v24.0';
    }

    public function run(InstagramAccount $account, InstagramMedia $media, bool $apply, bool $resume = false, bool $recent = false, int $maxRequests = 12): array
    {
        if (! self::available($account) || ! $account->activeMedia()->whereKey($media->id)->where('media_id', $media->media_id)->exists()) {
            throw new RuntimeException('invalid_target');
        }
        $token = InstagramCredentials::token($account, 'comments');
        $generation = InstagramCredentials::generation($account);
        $key = 'ig:comments:'.$generation.':'.$media->id.':'.(int) $apply.':'.(int) $recent;
        $saved = $resume ? Cache::get($key) : null;
        $tasks = $saved ? Crypt::decrypt($saved) : [['parent' => null, 'after' => null, 'seen' => []]];
        $started = now()->startOfSecond();
        $rows = [];
        $requests = $skipped = 0;
        $budget = max(1, min(12, $maxRequests, config('services.instagram.comment_requests', 12)));
        while ($tasks && $requests < $budget) {
            $task = array_shift($tasks);
            $parent = $task['parent'];
            $edge = $parent === null ? $this->identifier($media->media_id).'/comments' : $this->identifier($parent).'/replies';
            $params = $parent === null ? ['fields' => self::FIELDS.',replies.limit(3){'.self::FIELDS.'}', 'limit' => 10] : ['fields' => self::FIELDS, 'limit' => 20];
            if ($task['after'] !== null) {
                $params['after'] = $task['after'];
            }
            InstagramCredentials::ensureCurrent($account);
            $this->checkCooldown($account);
            $requests++;
            try {
                $page = $this->client->listProbe($edge, $token, $params);
            } catch (VerificationFailed $e) {
                if ($parent === null || $e->reason !== 'provider_rejected') {
                    throw $e;
                }
                $skipped++;

                continue;
            } catch (HttpException $e) {
                $this->cooldown($account, $e);
                throw $e;
            }
            if (count($page['data']) > $params['limit']) {
                throw new RuntimeException('invalid_page');
            }
            $after = $this->cursor($page, $task['seen'], $token);
            foreach ($page['data'] as $item) {
                try {
                    $id = $this->collect($rows, $item, $parent, $account);
                    if ($parent !== null) {
                        continue;
                    }
                    $children = $item['replies'] ?? ['data' => []];
                    if (! is_array($children['data'] ?? null) || ! array_is_list($children['data']) || count($children['data']) > 3
                        || isset($children['error']) || ! empty($children['errors']) || ! empty($children['partial']) || ! empty($children['is_partial'])) {
                        throw new RuntimeException('invalid_replies');
                    }
                    $visited = [];
                    $next = $this->cursor($children, $visited, $token);
                    if ($next !== null) {
                        $tasks[] = ['parent' => $id, 'after' => $next, 'seen' => $visited];
                    }
                    foreach ($children['data'] as $reply) {
                        try {
                            $this->collect($rows, $reply, $id, $account);
                        } catch (RuntimeException|InvalidFormatException) {
                            $skipped++;
                        }
                    }
                } catch (RuntimeException|InvalidFormatException) {
                    $skipped++;
                }
            }
            if ($after !== null && (! $recent || $parent !== null)) {
                $task['after'] = $after;
                $tasks[] = $task;
            }
        }
        $created = $this->persist($account, $media, $rows, $apply, started: $started);
        if ($apply || $resume) {
            if ($tasks) {
                Cache::put($key, Crypt::encrypt($tasks), 86400);
            } else {
                Cache::forget($key);
            }
        }
        $parents = count(array_filter($rows, fn ($row) => $row['parent_comment_id'] === null));

        return ['parents' => $parents, 'replies' => count($rows) - $parents, 'requests' => $requests, 'new' => $created,
            'inserted' => $apply ? $created : 0, 'skipped' => $skipped, 'remaining' => count($tasks)];
    }

    public function checkCooldown(InstagramAccount $a): void
    {
        if (Cache::has('comments:cooldown:'.InstagramCredentials::generation($a))) {
            throw new VerificationFailed('rate_limited', 'Try again later.', retryAfter: 60);
        }
    }

    public function cooldown(InstagramAccount $a, HttpException $error): void
    {
        if ($wait = $error->getHeaders()['Retry-After'] ?? null) {
            Cache::put('comments:cooldown:'.InstagramCredentials::generation($a), true, max(60, (int) $wait));
            throw new VerificationFailed('rate_limited', 'Try again later.', retryAfter: (int) $wait);
        }
    }

    public function persist(InstagramAccount $account, InstagramMedia $media, #[\SensitiveParameter] array $rows, bool $apply, bool $webhook = false, ?\DateTimeInterface $started = null): int
    {
        $generation = InstagramCredentials::generation($account);

        return DB::transaction(function () use ($account, $generation, $media, $rows, $apply, $webhook, $started) {
            $fresh = InstagramAccount::where('slot', InstagramAccount::SLOT)->when($apply, fn ($q) => $q->lockForUpdate())->findOrFail($account->id);
            if (InstagramCredentials::generation($fresh) !== $generation) {
                throw new RuntimeException('account_changed');
            }
            InstagramCredentials::token($fresh, 'comments');
            $fresh->activeMedia()->whereKey($media->id)->where('media_id', $media->media_id)
                ->when($apply, fn ($q) => $q->lockForUpdate())->firstOrFail();
            $ids = array_unique([...array_keys($rows), ...array_filter(array_column($rows, 'parent_comment_id'))]);
            $known = InstagramComment::where('instagram_media_id', $media->id)->whereIn('comment_id', array_map('strval', $ids))->get()->keyBy('comment_id');
            // An older Graph page must not reverse a moderation action committed during this import.
            $moderated = $started && $apply ? DB::table('instagram_comment_actions')
                ->whereIn('comment_id', $known->pluck('id'))->whereIn('action', ['hide', 'unhide'])
                ->where('status', 'successful')->where('updated_at', '>=', $started)
                ->pluck('comment_id')->flip() : collect();
            $unread = [];
            $changed = false;
            $new = 0;
            foreach ($rows as $data) {
                $comment = $known->get($data['comment_id']) ?? new InstagramComment;
                if ($comment->exists && $comment->parent_comment_id !== $data['parent_comment_id']) {
                    throw new RuntimeException('parent_changed');
                }
                if ($comment->deleted_at || ($webhook && $comment->exists)) {
                    continue;
                }
                $parent = $data['parent_comment_id'];
                $root = $parent === null ? null : $known->get($parent);
                if ($parent !== null && (! $root || $root->parent_comment_id || $root->deleted_at)) {
                    if ($root?->deleted_at) {
                        continue;
                    }
                    // A preview can resume a reply cursor without persisting its parent.
                    if (! $apply && ! $root) {
                        $new++;

                        continue;
                    }
                    throw new RuntimeException('invalid_parent');
                }
                $new += (int) ! $comment->exists;
                if (! $apply) {
                    continue;
                }
                if (! $comment->exists && $root && empty($data['business'])) {
                    $unread[] = $root->id;
                }
                if ($moderated->has($comment->id)) {
                    unset($data['hidden']);
                }
                if ($comment->business) {
                    $data['business'] = true;
                }
                foreach (['body', 'username'] as $field) {
                    if (isset($data[$field]) && $data[$field] === $comment->$field) {
                        unset($data[$field]);
                    }
                }
                $comment->forceFill($data + ['instagram_media_id' => $media->id, 'root_id' => $root?->id]);
                $changed = $changed || $comment->isDirty();
                $comment->synced_at = now();
                $comment->saveOrFail();
                $known->put($comment->comment_id, $comment);
            }
            if ($unread) {
                InstagramComment::whereIn('id', $unread)->update(['read_at' => null]);
            }
            if ($changed) {
                CommentRealtime::notify($fresh, $webhook ? 'incoming' : 'sync');
            }

            return $new;
        }, 3);
    }

    public function webhook(InstagramAccount $a, array $value, int $time): array
    {
        $id = $this->identifier($value['id'] ?? null);
        $mediaId = $value['media']['id'] ?? null;
        if (! $mediaId || ! isset($value['text']) || ! $time) {
            $value = $this->detail($a, $id, $mediaId);
            $mediaId = $value['media']['id'] ?? null;
        }
        $media = $a->activeMedia()->where('media_id', $this->identifier($mediaId))->first();
        if (! $media) {
            throw new VerificationFailed('unavailable', 'Media unavailable.');
        }
        $rows = [];
        $parent = isset($value['parent_id']) ? $this->identifier($value['parent_id']) : null;
        if ($parent && ! InstagramComment::where('instagram_media_id', $media->id)->where('comment_id', $parent)->exists()) {
            $this->collect($rows, $this->detail($a, $parent, $mediaId), null, $a);
        }
        $value['timestamp'] ??= gmdate('c', $time);
        $this->collect($rows, $value, $parent, $a);

        return [$media, $rows];
    }

    private function detail(InstagramAccount $a, string $id, ?string $media): array
    {
        InstagramCredentials::ensureCurrent($a);
        $this->checkCooldown($a);
        try {
            $row = $this->client->facebook($id, InstagramCredentials::token($a, 'comments'), ['fields' => self::FIELDS.',media,parent_id']);
        } catch (HttpException $e) {
            $this->cooldown($a, $e);
            throw $e;
        }
        if (($row['id'] ?? null) !== $id || ($media !== null && ($row['media']['id'] ?? null) !== $media) || ! empty($row['partial']) || ! empty($row['errors'])) {
            throw new RuntimeException('invalid_comment');
        }

        return $row;
    }

    private function identifier(mixed $id): string
    {
        if (! is_string($id) || ! preg_match('/^[1-9][0-9]{0,31}$/D', $id)) {
            throw new RuntimeException('invalid_identifier');
        }

        return $id;
    }

    private function collect(array &$rows, mixed $item, ?string $parent, InstagramAccount $account): string
    {
        $id = $this->identifier($item['id'] ?? null);
        if (isset($item['parent_id']) && $item['parent_id'] !== $parent) {
            throw new RuntimeException('invalid_parent');
        }
        if (isset($rows[$id]) || $id === $parent || ! is_string($item['timestamp'] ?? null)
            || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:?\d\d)$/D', $item['timestamp'])) {
            throw new RuntimeException('invalid_comment');
        }
        $data = ['comment_id' => $id, 'parent_comment_id' => $parent,
            'published_at' => CarbonImmutable::parse($item['timestamp'])->utc()];
        $item['username'] ??= $item['from']['username'] ?? null;
        if (isset($item['from']['id'])) {
            $data['business'] = $item['from']['id'] === $account->instagram_user_id;
        }
        foreach (['text' => 'body', 'username' => 'username', 'like_count' => 'like_count', 'hidden' => 'hidden'] as $key => $field) {
            if (! isset($item[$key])) {
                continue;
            }
            $value = $item[$key];
            $valid = match ($key) {
                'hidden' => is_bool($value),
                'like_count' => is_int($value) && $value >= 0,
                default => is_string($value),
            };
            if (! $valid) {
                throw new RuntimeException('invalid_field');
            }
            if (is_string($value)) {
                $value = preg_replace('~https?://\S*(?:fbcdn\.net|cdninstagram\.com|access_token=|[?&](?:sig|signature)=)\S*~iu', '[private link]', str_replace(InstagramCredentials::token($account, 'comments'), '[redacted]', $value));
            }
            $data[$field] = $value;
        }
        $rows[$id] = $data;

        return $id;
    }

    private function cursor(array $page, array &$visited, #[\SensitiveParameter] string $token): ?string
    {
        $paging = $page['paging'] ?? [];
        if (! is_array($paging) || ! empty($paging['partial']) || (! empty($page['has_more']) && empty($paging['next']))) {
            throw new RuntimeException('invalid_page');
        }
        if (! array_key_exists('next', $paging) && empty($paging['has_next_page']) && empty($paging['has_more'])) {
            return null;
        }
        // Never follow provider URLs. Rebuild the same edge with the opaque cursor only.
        $after = $paging['cursors']['after'] ?? null;
        if (! is_string($after) || ! preg_match('~^[A-Za-z0-9_+./=-]{1,2048}$~D', $after)
            || str_contains($after, $token) || isset($visited[$after]) || count($visited) >= 500) {
            throw new RuntimeException('invalid_page');
        }
        $visited[$after] = true;

        return $after;
    }
}
