<?php

namespace App\Http\Controllers;

use App\Jobs\SyncInstagramComments;
use App\Models\InstagramAccount;
use App\Models\InstagramComment;
use App\Services\Instagram\AssetLinks;
use App\Services\Instagram\CommentActions;
use App\Services\Instagram\CommentImport;
use App\Services\Instagram\CommentRealtime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

final class InstagramCommentController extends Controller
{
    private function account(): InstagramAccount
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        abort_unless($a && $a->unified_login && $a->connectionStatus() === 'connected', 409, 'Connect Instagram first.');

        return $a;
    }

    private function roots(InstagramAccount $a, ?int $media = null): Builder
    {
        return InstagramComment::owned($a)->whereNull('root_id')
            ->when($media, fn ($q) => $q->where('instagram_media_id', $media));
    }

    private function filtered(Builder $roots, string $filter): Builder
    {
        $business = fn ($q) => $q->where('business', true);

        return match ($filter) {
            'unread' => $roots->whereNull('read_at')->where('business', false),
            'unanswered' => $roots->where('business', false)->whereDoesntHave('replies', $business),
            'replied' => $roots->whereHas('replies', $business),
            'hidden' => $roots->where('hidden', true),
            default => $roots
        };
    }

    private function item(InstagramComment $comment, bool $admin, bool $preview = false): array
    {
        $data = $comment->only('id', 'username', 'business', 'hidden', 'published_at', 'like_count') + [
            'text' => $preview ? Str::limit($comment->body ?? '', 120) : $comment->body,
            'actions' => $admin ? CommentActions::allowed($comment) : [],
        ];
        if (! $comment->root_id) {
            $media = $comment->media;
            $link = $media->permalink ?? '';
            $data += ['unread' => ! $comment->business && ! $comment->read_at, 'replies_count' => $comment->replies_count,
                'media' => AssetLinks::media($media) + $media->only('id', 'kind', 'published_at', 'comments_count', 'like_count') + [
                    'caption' => $preview ? null : Str::limit(preg_replace('~https?://\S+~iu', '[link]', $media->caption ?? ''), 300),
                    'permalink' => preg_match('~^https://(?:www\.)?instagram\.com/(?:p|reel|tv)/[A-Za-z0-9_-]+/?$~D', $link) ? $link : null,
                ]];
        }

        return $data;
    }

    public function index(Request $request): array
    {
        $input = $request->validate(['page' => 'sometimes|integer|min:1|max:10000', 'filter' => 'sometimes|in:all,unread,unanswered,replied,hidden',
            'search' => $request->isMethod('post') ? 'required|string|max:100' : 'prohibited', 'media_id' => 'sometimes|integer|min:1']);
        $a = $this->account();
        $media = $input['media_id'] ?? null;
        if ($media) {
            $a->activeMedia()->findOrFail($media);
        }
        $roots = $this->roots($a, $media);
        $counts = [];
        foreach (['all', 'unread', 'unanswered', 'replied', 'hidden'] as $name) {
            $counts[$name] = $this->filtered(clone $roots, $name)->count();
        }
        $query = $this->filtered($roots, $input['filter'] ?? 'all')->latest('published_at')->latest('id');
        $page = (int) ($input['page'] ?? 1);
        $term = trim($input['search'] ?? '');
        if ($term !== '') {
            // Stream decrypted root fields in bounded batches. Never persist a plaintext search index.
            $ids = (clone $query)->select('id', 'username', 'body')->lazy(100)
                ->filter(fn ($row) => mb_stripos($row->username ?? '', $term) !== false || mb_stripos($row->body ?? '', $term) !== false)
                ->skip(($page - 1) * 25)->take(26)->pluck('id')->all();
            $query->whereKey($ids);
        } else {
            $query->offset(($page - 1) * 25);
        }
        $rows = $query->with('media')->withCount('replies')->limit(26)->get();
        $epoch = CommentRealtime::epoch($a);
        $admin = $request->user()->can('administrator') && CommentImport::available($a);

        return ['data' => $rows->take(25)->map(fn ($c) => $this->item($c, $admin, true))->values(),
            'counts' => $counts, 'meta' => ['page' => $page, 'has_more' => $rows->count() > 25], 'generation' => $epoch,
            'realtime' => CommentRealtime::settings($a), 'can_manage' => $admin, 'sync' => Cache::get('comments:sync:'.$epoch, 'idle')];
    }

    public function show(Request $request, int $comment): array
    {
        $request->validate(['page' => 'sometimes|integer|min:1|max:10000']);
        $a = $this->account();
        $root = $this->roots($a)->with('media')->withCount('replies')->findOrFail($comment);
        $admin = $request->user()->can('administrator') && CommentImport::available($a);
        $replies = $root->replies()->where('instagram_media_id', $root->instagram_media_id)->oldest('published_at')->oldest('id')->simplePaginate(25);
        $pending = DB::table('instagram_comment_actions')->whereIn('comment_id', InstagramComment::whereKey($root->id)->orWhere('root_id', $root->id)->select('id'))
            ->whereIn('status', ['pending', 'unknown'])->latest('id')->first();

        return ['data' => $this->item($root, $admin), 'replies' => $replies->getCollection()->map(fn ($c) => $this->item($c, $admin)),
            'meta' => ['page' => $replies->currentPage(), 'has_more' => $replies->hasMorePages()],
            'review' => $pending && ($pending->status === 'unknown' || now()->subMinute()->gt($pending->created_at)) ? 'unknown' : $pending?->status];
    }

    public function read(Request $request, int $comment): array
    {
        $a = $this->account();
        $root = $this->roots($a)->findOrFail($comment);
        if ($this->roots($a)->whereKey($root->id)->whereNull('read_at')->update(['read_at' => now()])) {
            CommentRealtime::notify($a, 'read');
        }

        return ['data' => ['read' => true]];
    }

    public function action(Request $request, CommentActions $actions, int $comment, string $action): array
    {
        $data = $request->validate(['generation' => 'required|string|size:24', 'client_id' => 'required|uuid',
            'message' => $action === 'reply' ? 'required|string|max:2200' : 'prohibited',
            'confirmed' => $action === 'delete' ? 'required|accepted' : 'prohibited']);

        return ['data' => $actions->perform($comment, $request->user()->id, $action, $data)];
    }

    public function status(): array
    {
        return ['data' => ['state' => Cache::get('comments:sync:'.CommentRealtime::epoch($this->account()), 'idle')]];
    }

    public function sync(Request $request): JsonResponse
    {
        $input = $request->validate(['media_id' => 'sometimes|integer|min:1']);
        $a = $this->account();
        abort_unless(CommentImport::available($a), 403);
        if (isset($input['media_id'])) {
            $a->activeMedia()->findOrFail($input['media_id']);
        }
        $epoch = CommentRealtime::epoch($a);
        $key = 'comments:sync:'.$epoch;
        $queued = Cache::lock($key.':start', 10)->get(function () use ($key, $a, $epoch, $input) {
            abort_if(in_array(Cache::get($key), ['running', 'queued'], true), 409);
            abort_unless(in_array(config('queue.default'), ['redis', 'database'], true), 503);
            Cache::put($key, 'queued', 600);
            try {
                Queue::pushOn('instagram-comments', new SyncInstagramComments($a->id, $epoch, $input['media_id'] ?? null));
            } catch (Throwable) {
                Cache::forget($key);
                abort(503, 'Sync is unavailable.');
            }

            return true;
        });
        abort_unless($queued, 409);

        return response()->json(['data' => ['state' => 'queued']], 202);
    }
}
