<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublishingRequest;
use App\Http\Resources\PublicationResource;
use App\Jobs\PublishInstagram;
use App\Models\InstagramAccount;
use App\Models\InstagramPublication;
use App\Models\PublicationAsset;
use App\Publishing\PublishingApi;
use App\Publishing\Uploads;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class PublishingController extends Controller
{
    public function __construct(private PublishingApi $api, private Uploads $uploads) {}

    private function account(bool $lock = false): InstagramAccount
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        abort_unless($a && $a->connectionStatus() === 'connected', 409, 'Connect an active Instagram account.');

        return $a;
    }

    public function capabilities(): array
    {
        return ['data' => $this->api->capabilities($this->account())];
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate(['status' => 'sometimes|in:draft,scheduled,published,failed', 'from' => 'required_with:to|date_format:Y-m-d', 'to' => 'required_with:from|date_format:Y-m-d|after:from', 'page' => 'sometimes|integer|min:1']);
        $q = InstagramPublication::connected($this->account())->with('assets');
        if (isset($filters['status'])) {
            $q->whereIn('status', match ($filters['status']) {
                'failed' => ['failed', 'needs_review'],'scheduled' => ['scheduled', 'queued', 'processing'],default => [$filters['status']]
            });
        }
        if (isset($filters['from'])) {
            $start = CarbonImmutable::parse($filters['from'], 'Asia/Dubai')->utc();
            $end = CarbonImmutable::parse($filters['to'], 'Asia/Dubai')->utc();
            abort_if($start->diffInDays($end) > 42, 422, 'Choose up to six weeks.');
            $q->whereIn('status', ['published', 'scheduled', 'queued', 'processing'])->whereRaw('COALESCE(published_at, scheduled_at, created_at) >= ? AND COALESCE(published_at, scheduled_at, created_at) < ?', [$start, $end]);
        }

        return PublicationResource::collection($q->latest('id')->paginate(30));
    }

    public function show(int $post): PublicationResource
    {
        return new PublicationResource(InstagramPublication::connected($this->account())->with(['assets', 'events'])->findOrFail($post));
    }

    public function preview(int $asset): BinaryFileResponse
    {
        return $this->uploads->response($this->asset($asset));
    }

    private function asset(int $id): PublicationAsset
    {
        $a = $this->account();

        return PublicationAsset::whereNull('purged_at')->whereHas('publication', fn ($q) => $q->connected($a))->findOrFail($id);
    }

    public function deliver(int $asset, int $attempt): BinaryFileResponse
    {
        $file = $this->asset($asset);
        abort_unless($file->publication->status === 'processing' && $file->publication->attempt === $attempt, 404);

        return $this->uploads->response($file);
    }

    public function create(PublishingRequest $request): PublicationResource
    {
        $a = $this->account();
        $caps = $this->api->capabilities($a);
        abort_unless($request->validated('identity') === $caps['identity'], 409, 'Account changed. Reload the studio.');
        $type = $request->validated('type');
        abort_unless(in_array($type, $caps['types'], true), 422, 'This account does not support this format.');

        return DB::transaction(function () use ($a, $type, $request): PublicationResource {
            $current = $this->account(true);
            abort_unless($a->id === $current->id && $current->publishing_epoch === $a->publishing_epoch, 409);
            $p = new InstagramPublication;
            $p->forceFill($a->only(['provider', 'instagram_user_id', 'publishing_epoch']) + ['instagram_account_id' => $a->id, 'status' => 'draft', 'type' => $type, 'created_by' => $request->user()->id, 'caption' => $type === 'story' ? null : $request->validated('caption')]);
            $p->record('created', $request->user()->id);

            return new PublicationResource($p->refresh()->load('assets'));
        });
    }

    public function change(PublishingRequest $request, int $post, string $action): PublicationResource
    {
        $extension = null;
        if ($action === 'upload') {
            $original = InstagramPublication::connected($this->account())->findOrFail($post);
            $extension = $this->uploads->inspect($request->file('file'), $original->type);
        }

        return DB::transaction(function () use ($request, $post, $action, $extension): PublicationResource {
            $a = $this->account(true);
            $p = InstagramPublication::connected($a)->with('assets')->lockForUpdate()->findOrFail($post);
            abort_unless($p->revision === (int) $request->validated('revision'), 409, 'This publication changed. Reload before editing.');
            $allowed = match ($action) {
                'cancel' => ['scheduled', 'queued', 'draft', 'failed'],
                'delete' => ['draft'],
                'retry' => ['failed'],
                'save','schedule','publish' => ['draft', 'scheduled'],
                'edit' => ['scheduled', 'queued', 'failed'],
                default => ['draft']
            };
            abort_unless(in_array($p->status, $allowed, true) && ! $p->publish_requested_at, 409, 'This action is no longer available.');
            if (in_array($action, ['save', 'schedule', 'publish']) && $request->has('caption') && $p->type !== 'story') {
                $p->caption = $request->validated('caption');
            }
            switch ($action) {
                case 'edit':
                    $p->status = 'draft';
                    $p->scheduled_at = $p->next_step_at = $p->error = null;
                    break;
                case 'delete':
                case 'cancel':
                    $p->status = 'cancelled';
                    $p->next_step_at = null;
                    break;
                case 'order':
                    $ids = array_map('intval', $request->validated('ids'));
                    abort_unless($p->assets->count() === count($ids) && ! array_diff($p->assets->modelKeys(), $ids), 422, 'Include every attachment exactly once.');
                    foreach ($p->assets as $asset) {
                        $asset->position = array_search($asset->id, $ids, true) + 1;
                        $asset->saveOrFail();
                    }
                    break;
                case 'remove':
                    $asset = $p->assets->findOrFail((int) $request->validated('asset_id'));
                    $asset->delete();
                    DB::afterCommit(fn () => Storage::disk('publishing')->delete($asset->path));
                    break;
                case 'upload':
                    abort_if($p->assets->count() >= ($p->type === 'carousel' ? 10 : 1), 422, 'Attachment limit reached.');
                    $this->uploads->store($p, $request->file('file'), $extension);
                    break;
                case 'retry':
                case 'publish':
                case 'schedule':
                    abort_if(config('queue.default') === 'sync', 503, 'Configure an asynchronous publishing worker.');
                    abort_if($p->assets->count() < ($p->type === 'carousel' ? 2 : 1), 422, 'Add the required media before publishing.');
                    $date = $action === 'schedule' ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $request->validated('scheduled_at'), 'Asia/Dubai')->utc() : null;
                    abort_if($date && $date->isPast(), 422, 'Choose a future time in Dubai.');
                    $p->status = $date ? 'scheduled' : 'queued';
                    $p->scheduled_at = $date;
                    $p->next_step_at = $date ?? now();
                    $p->error = $p->started_at = $p->container_id = null;
                    $p->polls = $p->failures = 0;
                    $p->assets()->update(['container_id' => null, 'ready' => false]);
                    if (! $date) {
                        PublishInstagram::dispatch($p->id)->afterCommit();
                    }
                    break;
            }
            $p->record($action, $request->user()->id);
            if ($action === 'delete') {
                $p->delete();
            }

            return new PublicationResource($p->load('assets'));
        });
    }
}
