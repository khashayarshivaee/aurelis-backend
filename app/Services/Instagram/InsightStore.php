<?php

namespace App\Services\Instagram;

use App\Models\InstagramAccount;
use App\Models\InstagramAccountInsight;
use App\Models\InstagramAudienceSnapshot;
use App\Models\InstagramFollowerSnapshot;
use App\Models\InstagramMediaInsight;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

final class InsightStore
{
    public static function scope(InstagramAccount $a): array
    {
        return ['instagram_account_id' => $a->id, 'provider' => $a->provider, 'instagram_user_id' => $a->instagram_user_id];
    }

    private function save(Model $model, array $fields): void
    {
        $model->forceFill($fields + ['synced_at' => now()])->saveOrFail();
    }

    private function number(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private function buckets(#[SensitiveParameter] array $row, string $dimension, #[SensitiveParameter] string $token): array
    {
        $values = [];
        foreach ($row['total_value']['breakdowns'] ?? [] as $group) {
            if (($group['dimension_keys'] ?? []) !== [$dimension]) {
                continue;
            }
            foreach ($group['results'] ?? [] as $item) {
                $label = $item['dimension_values'][0] ?? null;
                $value = $this->number($item['value'] ?? null);
                if (is_string($label) && preg_match("/^[\p{L}\p{M}0-9_ ,.'’()+\-]{1,100}$/uD", $label) && ! str_contains($label, $token) && $value !== null) {
                    $values[$label] = $value;
                }
            }
        }

        return $values;
    }

    /** Return unavailable names without erasing any previous valid observations. */
    public function record(InstagramAccount $account, array $task, #[SensitiveParameter] array $data): array
    {
        $scope = self::scope($account);
        $today = today()->toDateString();
        if ($task['kind'] === 'profile') {
            $followers = $this->number($data['followers_count'] ?? null);
            if ($followers === null) {
                return ['followers'];
            }
            $this->save(InstagramFollowerSnapshot::firstOrNew($scope + ['day' => $today]), ['followers' => $followers]);

            return [];
        }
        $rows = array_column($data, null, 'name');
        if (in_array($task['kind'], ['audience', 'activity'], true)) {
            $dimension = $task['dimension'] ?? 'hour';
            $row = $rows[$task['metrics'][0]] ?? [];
            if ($dimension === 'hour') {
                $series = $row['values'] ?? [];
                $values = [];
                foreach ($series[array_key_last($series)]['value'] ?? [] as $hour => $count) {
                    if (preg_match('/^(?:[01]?[0-9]|2[0-3])$/D', (string) $hour) && $this->number($count) !== null) {
                        $values[(int) $hour] = $count;
                    }
                }
                ksort($values);
            } else {
                $values = $this->buckets($row, $dimension, InstagramCredentials::token($account, 'analytics'));
            }
            if (! $values) {
                return [$dimension];
            }
            $this->save(InstagramAudienceSnapshot::firstOrNew($scope + ['day' => $today, 'dimension' => $dimension]), ['timeframe' => $dimension === 'hour' ? 'lifetime' : 'this_month', 'buckets' => $values]);

            return [];
        }
        $values = [];
        foreach ($task['metrics'] as $name) {
            $row = $rows[$name] ?? [];
            if ($name === 'follows_and_unfollows') {
                $flow = $this->buckets($row, 'follow_type', InstagramCredentials::token($account, 'analytics'));
                $values['follows'] = $flow['FOLLOWER'] ?? null;
                $values['unfollows'] = $flow['NON_FOLLOWER'] ?? null;
            } else {
                $values[$name] = $this->number($task['kind'] === 'media' ? ($row['values'][0]['value'] ?? null) : ($row['total_value']['value'] ?? null));
            }
        }
        if (array_key_exists('follows', $values) && ! isset($values['follows'],$values['unfollows'])) {
            // A partial breakdown cannot be combined with a previous observation.
            return InsightRegistry::FLOWS;
        }
        $valid = array_filter($values, fn ($value) => $value !== null);
        if ($task['kind'] === 'media' && $valid) {
            $media = $account->media()->where('media_id', $task['id'])->firstOrFail();
            $model = InstagramMediaInsight::firstOrNew(['instagram_media_id' => $media->id]);
            $timestamps = array_fill_keys(array_keys($valid), now()->toISOString());
            $this->save($model, $valid + ['observations' => $timestamps + ($model->observations ?? [])]);
        } elseif ($task['kind'] === 'account') {
            // All metrics in the same response share an observation time, including both flow directions.
            $observedAt = now();
            foreach ($valid as $metric => $value) {
                $model = InstagramAccountInsight::firstOrNew($scope + ['aggregation' => $task['aggregation'], 'start_date' => $task['from'], 'end_date' => $task['to'], 'metric' => $metric]);
                $this->save($model, ['value' => $value, 'synced_at' => $observedAt]);
            }
        }

        return array_keys(array_diff_key($values, $valid));
    }
}
