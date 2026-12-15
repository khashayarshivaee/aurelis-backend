<?php

namespace App\Http\Controllers;

use App\Http\Requests\InstagramMediaRequest;
use App\Http\Resources\InstagramMediaResource;
use App\Models\InstagramAccount;
use App\Services\Instagram\MediaSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InstagramMediaController extends Controller
{
    private function account(): ?InstagramAccount
    {
        return InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
    }

    public function index(InstagramMediaRequest $request): AnonymousResourceCollection
    {
        $account = $this->account();
        abort_unless($account, 409, 'Connect Instagram first.');
        $query = $account->activeMedia();
        if ($request->filled('search')) {
            $term = strtr($request->validated('search'), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("caption LIKE ? ESCAPE '!'", ['%'.$term.'%']);
        }
        if ($request->filled('type')) {
            $query->where('kind', $request->validated('type'));
        }
        if ($request->filled('from')) {
            $query->where('published_at', '>=', $request->date('from')->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('published_at', '<', $request->date('to')->startOfDay()->addDay());
        }
        $order = $request->validated('sort') === 'oldest' ? 'asc' : 'desc';

        return InstagramMediaResource::collection($query->orderBy('published_at', $order)->orderBy('id', $order)->paginate(12));
    }

    public function show(string $media): InstagramMediaResource
    {
        $account = $this->account();
        abort_unless($account, 404);

        return new InstagramMediaResource($account->activeMedia()->with('children')->where('media_id', $media)->firstOrFail());
    }

    public function status(MediaSync $service): JsonResponse
    {
        return response()->json(['data' => $service->status($this->account())]);
    }

    public function sync(Request $request, MediaSync $service): JsonResponse
    {
        $input = $request->validate(['mode' => ['sometimes', 'in:incremental,full']]);
        $account = $this->account();
        if ($account?->connectionStatus() !== 'connected') {
            return response()->json(['message' => 'Reconnect Instagram first.'], 409);
        }
        $service->start($account, ($input['mode'] ?? 'full') === 'incremental');

        return response()->json(['data' => $service->status($account->refresh())], 202);
    }
}
