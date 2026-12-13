<?php

namespace App\Http\Controllers;

use App\Http\Requests\InstagramAnalyticsRequest;
use App\Models\InstagramAccount;
use App\Models\InstagramAccountInsight;
use App\Models\InstagramAudienceSnapshot;
use App\Models\InstagramFollowerSnapshot;
use App\Models\InstagramMedia;
use App\Models\InstagramMediaInsight;
use App\Services\Instagram\AnalyticsSync;
use App\Services\Instagram\AssetLinks;
use App\Services\Instagram\InsightRegistry;
use App\Services\Instagram\InsightStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class InstagramAnalyticsController extends Controller
{
    private function account(): InstagramAccount
    {
        $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        abort_unless($account, 409, 'Connect Instagram first.');

        return $account;
    }

    private function period(array $scope, ?array $range): array
    {
        $values = array_fill_keys([...InsightRegistry::ACCOUNT, ...InsightRegistry::RETIRED, ...InsightRegistry::FLOWS, 'net_growth'], null);
        $observed = [];
        if ($range) {
            $rows = InstagramAccountInsight::where($scope)->where('aggregation', 'period')->where('start_date', $range[0])->where('end_date', $range[1])->get();
            foreach ($rows as $row) {
                $values[$row->metric] = $row->value;
                $observed[$row->metric] = $row->synced_at->toISOString();
            }
            if (isset($values['follows'], $values['unfollows']) && $observed['follows'] === $observed['unfollows']) {
                $values['net_growth'] = $values['follows'] - $values['unfollows'];
            }
        }

        return compact('values', 'observed', 'range');
    }

    public function overview(InstagramAnalyticsRequest $request): JsonResponse
    {
        $account = $this->account();
        $scope = InsightStore::scope($account);
        [$from, $to] = $request->range();
        $previous = InsightRegistry::previous($from, $to);
        $current = $this->period($scope, [$from, $to]);
        $prior = $this->period($scope, $previous);
        $daily = InstagramAccountInsight::where($scope)->where('aggregation', 'daily')->whereBetween('start_date', [$from, $to])->get()->groupBy('start_date');
        $snapshots = InstagramFollowerSnapshot::where($scope)->whereBetween('day', [$from, $to])->pluck('followers', 'day');
        $series = [];
        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            $date = $day->toDateString();
            $series[] = ['date' => $date, 'followers' => $snapshots->get($date)] + ($daily->get($date)?->pluck('value', 'metric')->all() ?? []) + array_fill_keys([...InsightRegistry::TREND, ...InsightRegistry::FLOWS], null);
        }
        $latest = InstagramFollowerSnapshot::where($scope)->latest('day')->first();

        return response()->json(['data' => compact('current', 'prior', 'series') + ['timezone' => 'UTC', 'unsupported' => InsightRegistry::RETIRED, 'aggregation' => 'total_value', 'username' => $account->username,
            'followers' => $latest?->followers, 'snapshot_date' => $latest?->day, 'previous_followers' => $previous ? InstagramFollowerSnapshot::where($scope)->where('day', $previous[1])->value('followers') : null]]);
    }

    public function audience(InstagramAnalyticsRequest $request): JsonResponse
    {
        $scope = InsightStore::scope($this->account());
        $data = [];
        foreach ([...InsightRegistry::DIMENSIONS, 'hour'] as $dimension) {
            $row = InstagramAudienceSnapshot::where($scope)->where('dimension', $dimension)->latest('day')->first();
            $data[$dimension] = $row?->only(['day', 'timeframe', 'buckets', 'synced_at', 'timezone']);
        }

        return response()->json(['data' => $data]);
    }

    private function performance(InstagramMedia $media, ?InstagramMediaInsight $insight): array
    {
        $metrics = InsightRegistry::media($media->kind);

        return AssetLinks::media($media) + $media->only(['media_id', 'kind', 'published_at', 'media_type', 'permalink']) +
            ['aggregation' => 'lifetime', 'metrics' => ($insight?->only($metrics) ?? []) + array_fill_keys($metrics, null),
                'observations' => $insight?->observations ?? [], 'synced_at' => $insight?->synced_at];
    }

    public function media(InstagramAnalyticsRequest $request, string $media): JsonResponse
    {
        $post = $this->account()->media()->where('media_id', $media)->firstOrFail();

        return response()->json(['data' => $this->performance($post, InstagramMediaInsight::where('instagram_media_id', $post->id)->first())]);
    }

    public function content(InstagramAnalyticsRequest $request): JsonResponse
    {
        $sort = $request->validated('sort', 'views');
        $base = $this->account()->media()->getQuery()->leftJoin('instagram_media_insights as i', 'i.instagram_media_id', '=', 'instagram_media.id');
        $formats = (clone $base)->selectRaw("kind, AVG(i.$sort) as average, COUNT(i.$sort) as measured")->groupBy('kind')->get()->map->only(['kind', 'average', 'measured']);
        if ($request->filled('type')) {
            $base->where('kind', $request->validated('type'));
        }
        $posts = $base->select('instagram_media.*')->orderByDesc('i.'.$sort)->orderByDesc('instagram_media.id')->paginate(8);
        $insights = InstagramMediaInsight::whereIn('instagram_media_id', $posts->pluck('id'))->get()->keyBy('instagram_media_id');

        return response()->json(['data' => $posts->getCollection()->map(fn ($post) => $this->performance($post, $insights->get($post->id))),
            'formats' => $formats, 'page' => $posts->currentPage(), 'pages' => $posts->lastPage()]);
    }

    public function status(InstagramAnalyticsRequest $request, AnalyticsSync $sync): JsonResponse
    {
        return response()->json(['data' => $sync->status($this->account())]);
    }

    public function sync(InstagramAnalyticsRequest $request, AnalyticsSync $sync): JsonResponse
    {
        $account = $this->account();
        abort_unless($account->connectionStatus() === 'connected', 409, 'Reconnect Instagram first.');
        $sync->start($account, ...$request->range());

        return response()->json(['data' => $sync->status($account->refresh())], 202);
    }
}
