<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendInstagramReplyRequest;
use App\Models\InstagramAccount;
use App\Models\InstagramConversation;
use App\Models\InstagramMessage;
use App\Models\InstagramMessageAttachment;
use App\Services\Instagram\InboxRealtime;
use App\Services\Instagram\InboxReplies;
use App\Services\Instagram\InboxSync;
use App\Services\Instagram\MediaStream;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class InstagramInboxController extends Controller
{
    private function account(): InstagramAccount
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        abort_unless($a?->inboxReady(), 409, 'Connect a Facebook Page first.');

        return $a;
    }

    private function threads(Request $request): HasMany
    {
        $readThrough = DB::table('instagram_conversation_reads')
            ->select('through_id')
            ->whereColumn('instagram_conversation_id', 'instagram_messages.instagram_conversation_id')
            ->where('user_id', $request->user()->id);

        $relevant = InstagramMessage::query()->whereColumn('instagram_conversation_id', 'instagram_conversations.id')
            ->whereIn('content_kind', ['text', 'attachment', 'share', 'story']);

        return $this->account()->conversations()
            ->select('instagram_conversations.*')
            ->selectSub((clone $relevant)->select('direction')->latest('sent_at')->latest('id')->limit(1), 'last_direction')
            ->selectSub($relevant->selectRaw('1')->where('direction', 'outgoing')->limit(1), 'has_reply')
            ->with(['contact', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn ($q) => $q
                ->where('direction', 'incoming')->where('historical', false)
                ->whereRaw('instagram_messages.id > COALESCE(('.$readThrough->toSql().'), 0)', $readThrough->getBindings())]);
    }

    private function customer(InstagramConversation $thread): array
    {
        $contact = $thread->contact;

        return $contact->only('id', 'name', 'username', 'synced_at') + [
            'avatar_available' => $contact->getRawOriginal('avatar') !== null,
        ];
    }

    private function summary(InstagramConversation $thread): array
    {
        $latest = $thread->latestMessage;

        return $thread->only('id', 'activity_at', 'synced_at', 'unread_count') + [
            'new_request' => $thread->last_direction === 'incoming' && ! $thread->has_reply && ! $thread->accepted_at,
            'unanswered' => $thread->last_direction === 'incoming',
            'contact' => $this->customer($thread),
            'last_message' => $latest ? [
                'id' => $latest->id,
                'direction' => $latest->direction,
                'preview' => Str::limit($latest->body ?? match ($latest->content_kind) {
                    'unsupported' => 'Unsupported message',
                    'unknown' => 'Message unavailable',
                    'attachment' => 'Attachment',
                    'share' => 'Shared media',
                    'story' => 'Story',
                    default => '',
                }, 120),
                'sent_at' => $latest->sent_at,
            ] : null,
        ];
    }

    private function page(Request $request, Builder|HasMany $query, callable $format): array
    {
        $input = $request->validate(['page' => 'sometimes|integer|min:1|max:100000', 'per_page' => 'sometimes|integer|min:1|max:50']);
        $page = $query->simplePaginate((int) ($input['per_page'] ?? 25));

        return ['data' => $page->getCollection()->map($format)->values(), 'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'has_more' => $page->hasMorePages()]];
    }

    public function index(Request $request): array
    {
        return DB::transaction(fn () => $this->listing($request));
    }

    private function listing(Request $request): array
    {
        $query = $this->threads($request);
        $filter = $request->validate(['filter' => 'sometimes|in:all,unread,new_requests,unanswered'])['filter'] ?? 'all';
        $classified = DB::query()->fromSub($query->toBase(), 'threads');
        $conditions = [
            'unread' => 'unread_count > 0',
            'unanswered' => "last_direction = 'incoming'",
            'new_requests' => "last_direction = 'incoming' AND has_reply IS NULL AND accepted_at IS NULL",
        ];
        $counts = (clone $classified)->selectRaw('COUNT(*) AS total');
        foreach ($conditions as $key => $condition) {
            $counts->selectRaw("COUNT(CASE WHEN $condition THEN 1 END) AS $key");
        }
        $totals = $counts->first();
        if ($filter !== 'all') {
            $query->whereIn('instagram_conversations.id', $classified->select('id')->whereRaw($conditions[$filter]));
        }
        $search = $request->validate(['search' => 'sometimes|string|max:100'])['search'] ?? '';
        if ($search !== '') {
            $term = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereHas('contact', fn ($q) => $q->whereRaw("(username LIKE ? ESCAPE '!' OR name LIKE ? ESCAPE '!')", [$term, $term]));
        }

        return $this->page($request, $query->orderByDesc('activity_at')->orderByDesc('id'), $this->summary(...)) + ['counts' => ['all' => (int) $totals->total, 'unread' => (int) $totals->unread, 'new_requests' => (int) $totals->new_requests, 'unanswered' => (int) $totals->unanswered], 'realtime' => InboxRealtime::settings($query->getParent())];
    }

    public function show(Request $request, int $conversation): array
    {
        return ['data' => $this->summary($this->threads($request)->findOrFail($conversation))];
    }

    public function contact(int $conversation): array
    {
        return ['data' => $this->customer($this->account()->conversations()->with('contact')->findOrFail($conversation))];
    }

    private function metadata(InstagramMessageAttachment $a): array
    {
        return $a->only('id', 'kind', 'width', 'height') + ['message_id' => $a->instagram_message_id, 'preview_available' => $a->getRawOriginal('private_source') !== null];
    }

    public function reply(SendInstagramReplyRequest $request, InboxReplies $replies, int $conversation): JsonResponse
    {
        $result = $replies->send($request, $conversation);

        return response()->json(['data' => $result], $result['status'] === 'blocked' ? 409 : 200);
    }

    public function messages(Request $request, InboxReplies $replies, int $conversation): array
    {
        $account = $this->account();
        $thread = $account->conversations()->findOrFail($conversation);
        $query = $thread->messages()->with(['attachments' => fn ($q) => $q->orderBy('id')]);
        $after = $request->validate(['after_id' => 'sometimes|integer|min:1'])['after_id'] ?? null;
        if ($after) {
            // Delivery order is independent of the provider timestamp. Catch up by local insertion ID.
            $query->where('id', '>', $after)->orderBy('id');
        } else {
            $query->orderByDesc('sent_at')->orderByDesc('id');
        }

        return $this->page($request, $query, fn (InstagramMessage $m) => $m->only('id', 'direction', 'body', 'sent_at', 'content_kind') + ['historical' => (bool) $m->historical, 'attachments' => $m->attachments->map($this->metadata(...))]) + ['eligibility' => $replies->eligibility($account, $thread), 'replies' => $replies->recent($thread, $request->user()->id)];
    }

    public function asset(Request $request, MediaStream $stream, int $conversation, ?int $attachment = null): Response
    {
        abort_if($request->getQueryString() !== null, 400);
        $thread = $this->account()->conversations()->findOrFail($conversation);
        $video = false;
        if ($attachment === null) {
            $url = $thread->contact->avatar;
        } else {
            $asset = InstagramMessageAttachment::whereIn('instagram_message_id', $thread->messages()->select('id'))
                ->whereIn('kind', ['image', 'video'])->findOrFail($attachment);
            $video = $asset->kind === 'video';
            $url = $asset->private_source;
        }
        abort_unless($url, 404);

        return $stream->respond($request, $url, $video, ($video ? 100 : 12) * 1048576);
    }

    public function media(Request $request, int $conversation): array
    {
        $thread = $this->account()->conversations()->findOrFail($conversation);
        $query = InstagramMessageAttachment::whereIn('instagram_message_id', $thread->messages()->select('id'))->orderByDesc('id');

        return $this->page($request, $query, $this->metadata(...));
    }

    public function accept(Request $request, int $conversation): array
    {
        return DB::transaction(function () use ($request, $conversation) {
            $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->lockForUpdate()->firstOrFail();
            abort_unless($account->inboxReady(), 409);
            $thread = $this->threads($request)->lockForUpdate()->findOrFail($conversation);
            if ($this->summary($thread)['new_request']) {
                $thread->forceFill(['accepted_at' => now(), 'accepted_by' => $request->user()->id])->saveOrFail();
                DB::afterCommit(fn () => app(InboxRealtime::class)->notify($account->id, $thread->id, 'summary'));
            }

            return ['data' => $this->summary($thread)];
        });
    }

    public function read(Request $request, int $conversation): array
    {
        $input = $request->validate(['through_id' => 'required|integer|min:1']);

        return DB::transaction(function () use ($request, $conversation, $input) {
            $account = $this->account();
            $thread = $account->conversations()->lockForUpdate()->findOrFail($conversation);
            $id = $thread->messages()->findOrFail($input['through_id'])->id;
            $key = ['user_id' => $request->user()->id, 'instagram_conversation_id' => $thread->id];
            $previous = (int) DB::table('instagram_conversation_reads')->where($key)->value('through_id');
            if ($id > $previous) {
                DB::afterCommit(fn () => app(InboxRealtime::class)->notify($account->id, $thread->id, 'read'));
            }
            $id = max($id, $previous);
            DB::table('instagram_conversation_reads')->updateOrInsert($key, ['through_id' => $id, 'read_at' => now()]);

            return ['data' => ['through_id' => $id]];
        });
    }

    public function sync(Request $request, InboxSync $sync): JsonResponse
    {
        $input = $request->validate(['mode' => 'sometimes|in:full,incremental', 'conversation_id' => 'sometimes|integer|min:1']);
        $a = $this->account();
        $id = isset($input['conversation_id']) ? $a->conversations()->findOrFail($input['conversation_id'])->id : null;
        $sync->start($a, $input['mode'] ?? 'incremental', $id);

        return response()->json(['data' => $sync->status($a)], 202);
    }

    public function status(InboxSync $sync): array
    {
        return ['data' => $sync->status($this->account())];
    }
}
