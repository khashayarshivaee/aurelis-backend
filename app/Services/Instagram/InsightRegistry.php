<?php

namespace App\Services\Instagram;

use Carbon\CarbonImmutable;

final class InsightRegistry
{
    public const PERMISSIONS = ['facebook' => 'instagram_manage_insights', 'instagram' => 'instagram_business_manage_insights'];

    public const ACCOUNT = ['views', 'reach', 'accounts_engaged', 'total_interactions', 'likes', 'comments', 'shares', 'saves', 'profile_links_taps'];

    public const RETIRED = ['profile_views'];

    public const TREND = ['views', 'reach', 'total_interactions'];

    public const FLOWS = ['follows', 'unfollows'];

    public const DIMENSIONS = ['age', 'gender', 'country', 'city'];

    public const MEDIA = ['views', 'reach', 'likes', 'comments', 'shares', 'saved', 'total_interactions'];

    public const WATCH = ['ig_reels_video_view_total_time', 'ig_reels_avg_watch_time'];

    public const SORT = ['views', 'reach', 'shares', 'saved', 'total_interactions'];

    public static function media(?string $kind): array
    {
        return match ($kind) {
            'reel' => [...self::MEDIA, ...self::WATCH],
            'image','video','carousel' => self::MEDIA,
            default => [],
        };
    }

    public static function previous(string $from, string $to): ?array
    {
        $start = CarbonImmutable::parse($from, 'UTC');
        $previous = $start->subDays((int) $start->diffInDays($to) + 1);

        return $previous < today('UTC')->subDays(90) ? null : [$previous->toDateString(), $start->subDay()->toDateString()];
    }

    public static function plan(string $from, string $to): array
    {
        $tasks = self::periods($from, $to);
        foreach (self::DIMENSIONS as $dimension) {
            $tasks[] = ['kind' => 'audience', 'metrics' => ['follower_demographics'], 'dimension' => $dimension];
        }
        $tasks[] = ['kind' => 'activity', 'metrics' => ['online_followers']];

        return [...$tasks, ...self::daily($from, $to)];
    }

    public static function recent(string $from, string $to): array
    {
        return [...self::periods($from, $to), ...self::daily($from, $to)];
    }

    private static function periods(string $from, string $to): array
    {
        $tasks = [['kind' => 'profile']];
        foreach ([[$from, $to], self::previous($from, $to)] as $range) {
            if ($range) {
                array_push($tasks, ...self::window($range[0], $range[1], 'period', self::ACCOUNT));
            }
        }

        return $tasks;
    }

    private static function daily(string $from, string $to): array
    {
        $tasks = [];
        for ($day = CarbonImmutable::parse($from); $day->toDateString() <= $to; $day = $day->addDay()) {
            array_push($tasks, ...self::window($day->toDateString(), $day->toDateString(), 'daily', self::TREND));
        }

        return $tasks;
    }

    private static function window(string $from, string $to, string $aggregation, array $metrics): array
    {
        $base = compact('from', 'to', 'aggregation') + ['kind' => 'account'];

        return [$base + ['metrics' => $metrics], $base + ['metrics' => ['follows_and_unfollows']]];
    }

    public static function query(array $task): array
    {
        $metric = implode(',', $task['metrics']);

        return ['metric' => $metric] + match ($task['kind']) {
            'account' => ['period' => 'day', 'metric_type' => 'total_value',
                'since' => CarbonImmutable::parse($task['from'], 'UTC')->timestamp,
                'until' => CarbonImmutable::parse($task['to'], 'UTC')->endOfDay()->timestamp,
            ] + ($metric === 'follows_and_unfollows' ? ['breakdown' => 'follow_type'] : []),
            'audience' => ['period' => 'lifetime', 'metric_type' => 'total_value', 'timeframe' => 'this_month', 'breakdown' => $task['dimension']],
            'activity' => ['period' => 'lifetime'],
            'media' => ['period' => 'lifetime'],
        };
    }
}
