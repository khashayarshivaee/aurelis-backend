<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use App\Models\InstagramComment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class CommentActions
{
    public static function allowed(InstagramComment $comment): array
    {
        if ($comment->deleted_at) {
            return [];
        }
        $actions = ['delete'];
        if (! $comment->business) {
            if ($comment->hidden !== null) {
                $actions[] = $comment->hidden ? 'unhide' : 'hide';
            }
            if (! $comment->root_id && ! $comment->hidden) {
                $actions[] = 'reply';
            }
        }

        return $actions;
    }

    private function account(string $epoch, bool $lock = false): InstagramAccount
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        abort_unless(CommentImport::available($a) && hash_equals(CommentRealtime::epoch($a), $epoch), 409);

        return $a;
    }

    public function perform(int $id, int $user, string $action, #[\SensitiveParameter] array $input): array
    {
        $epoch = $input['generation'];
        $text = $input['message'] ?? '';
        $fingerprint = hash_hmac('sha256', json_encode([$user, $id, $epoch, $action, $text], JSON_THROW_ON_ERROR), config('app.key'));
        $ledger = DB::table('instagram_comment_actions')->where('client_id', $input['client_id']);
        $reservation = DB::transaction(function () use ($id, $user, $action, $input, $epoch, $fingerprint, $ledger) {
            $a = $this->account($epoch, true);
            if ($prior = $ledger->first()) {
                abort_unless(hash_equals($prior->fingerprint, $fingerprint), 409);

                return ['status' => $prior->status === 'pending' && now()->subMinute()->gt($prior->created_at) ? 'unknown' : $prior->status, 'reason' => $prior->reason];
            }
            $comment = InstagramComment::owned($a)->lockForUpdate()->findOrFail($id);
            abort_unless(in_array($action, self::allowed($comment), true) && preg_match('/^[1-9]\d{0,31}$/D', $comment->comment_id), 409);
            $root = $comment->root_id ?? $comment->id;
            $thread = InstagramComment::where('instagram_media_id', $comment->instagram_media_id)->where(fn ($q) => $q->whereKey($root)->orWhere('root_id', $root));
            abort_unless((clone $thread)->whereNull('deleted_at')->whereKey($root)->exists(), 409);
            $history = DB::table('instagram_comment_actions')->whereIn('comment_id', $thread->select('id'));
            abort_if((clone $history)->whereIn('status', ['pending', 'unknown'])->exists(), 409, 'Check previous action before retrying.');
            abort_if((clone $history)->where('fingerprint', $fingerprint)->where('status', 'successful')->where('created_at', '>=', now()->subMinute())->exists(), 409);
            abort_if(Cache::has('comments:cooldown:'.InstagramCredentials::generation($a)), 429);
            DB::table('instagram_comment_actions')->insert(['client_id' => $input['client_id'], 'generation' => $epoch, 'comment_id' => $id, 'user_id' => $user,
                'fingerprint' => $fingerprint, 'action' => $action, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

            return $comment;
        }, 3);
        if (is_array($reservation)) {
            return $reservation;
        }
        $status = 'failed';
        $reason = 'connection_changed';
        try {
            $account = $this->account($epoch);
            $comment = InstagramComment::owned($account)->findOrFail($id);
            $token = InstagramCredentials::token($account, 'comments');
            $url = 'https://graph.facebook.com/'.config('services.instagram.version').'/'.$comment->comment_id;
            $http = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(3)->timeout(12);
            $status = 'unknown';
            $reason = 'needs_review';
            $response = match ($action) {
                'reply' => $http->asForm()->post($url.'/replies', ['message' => $text]),
                'delete' => $http->delete($url),
                default => $http->asForm()->post($url, ['hide' => $action === 'hide' ? 'true' : 'false']),
            };
            $code = $response->json('error.code');
            $reply = $response->json('id');
            if ($response->status() === 429 || in_array($code, [4, 17, 32, 613, 80002], true)) {
                Cache::put('comments:cooldown:'.InstagramCredentials::generation($account), true, max(60, (int) $response->header('Retry-After')));
            }
            if ($response->clientError() && is_int($code) && ! $reply && ! $response->json('success') && $response->status() !== 408) {
                $status = 'failed';
                $reason = match ($code) {
                    190,102 => 'authentication',10,200,230 => 'permission',4,17,32,613,80002 => 'rate_limited',default => 'rejected'
                };
            } elseif ($response->ok() && ! $response->json('error') && ! $response->json('errors') && ! $response->json('partial') &&
                ($action === 'reply' ? is_string($reply) && preg_match('/^[1-9]\d{0,31}$/D', $reply) : $response->json('success') === true)) {
                return DB::transaction(function () use ($epoch, $id, $action, $text, $reply, $ledger) {
                    $a = $this->account($epoch, true);
                    $target = InstagramComment::owned($a)->findOrFail($id);
                    if ($action === 'reply') {
                        $identity = ['instagram_media_id' => $target->instagram_media_id, 'comment_id' => $reply];
                        $child = InstagramComment::where($identity)->first() ?? (new InstagramComment)->forceFill($identity);
                        abort_if($child->exists && $child->root_id !== $target->id, 409);
                        $child->forceFill(['parent_comment_id' => $target->comment_id, 'root_id' => $target->id, 'business' => true,
                            'body' => $text, 'username' => $a->username, 'published_at' => $child->published_at ?? now(), 'synced_at' => now()])->saveOrFail();
                    } elseif ($action === 'delete') {
                        $target->forceFill(['deleted_at' => now()])->saveOrFail();
                    } else {
                        $target->forceFill(['hidden' => $action === 'hide'])->saveOrFail();
                    }
                    $ledger->update(['status' => 'successful', 'updated_at' => now()]);
                    CommentRealtime::notify($a, $action);

                    return ['status' => 'successful'];
                });
            }
        } catch (Throwable) {
            // After dispatch a transport or local commit failure cannot prove rejection.
        }
        $ledger->update(['status' => $status, 'reason' => $reason, 'updated_at' => now()]);

        return ['status' => $status, 'reason' => $reason];
    }
}
