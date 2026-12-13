<?php

namespace App\Services\Instagram;

use Carbon\CarbonImmutable;
use SensitiveParameter;
use UnexpectedValueException;

final class MediaNormalizer
{
    public function normalize(#[SensitiveParameter] array $row, #[SensitiveParameter] string $token, bool $child = false): array
    {
        $id = $row['id'] ?? null;
        if ((! is_string($id) && ! is_int($id)) || ! preg_match('/^[1-9][0-9]{0,31}$/D', (string) $id) || (string) $id === $token) {
            throw new UnexpectedValueException('Invalid media identifier.');
        }
        $type = $row['media_type'] ?? null;
        $asset = ['media_id' => (string) $id, 'media_type' => in_array($type, ['IMAGE', 'VIDEO', 'CAROUSEL_ALBUM'], true) ? $type : null,
            'media_url' => $this->url($row['media_url'] ?? null, $token),
            'thumbnail_url' => $this->url($row['thumbnail_url'] ?? null, $token)];
        if ($child) {
            return $asset;
        }
        $product = $row['media_product_type'] ?? null;
        $caption = $row['caption'] ?? null;
        $timestamp = $row['timestamp'] ?? null;
        if ($timestamp !== null && (! is_string($timestamp) || ! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:?\d\d)$/D', $timestamp))) {
            throw new UnexpectedValueException('Invalid publication date.');
        }
        $asset += [
            'kind' => match ($type) {
                'IMAGE' => 'image',
                'VIDEO' => $product === 'REELS' ? 'reel' : 'video',
                'CAROUSEL_ALBUM' => 'carousel',
                default => null,
            },
            'media_product_type' => is_string($product) && preg_match('/^[A-Z_]{1,32}$/D', $product) && ! str_contains($product, $token) ? $product : null,
            'caption' => is_string($caption) && ! str_contains(rawurldecode($caption), $token) ? $caption : null,
            'permalink' => $this->url($row['permalink'] ?? null, $token, true),
            'published_at' => $timestamp === null ? null : CarbonImmutable::parse($timestamp)->utc()->toDateTimeString(),
        ];
        foreach (['like_count', 'comments_count'] as $field) {
            $count = $row[$field] ?? null;
            $asset[$field] = is_int($count) && $count >= 0 ? $count : null;
        }

        return $asset;
    }

    private function url(mixed $value, #[SensitiveParameter] string $token, bool $permalink = false): ?string
    {
        if (! is_string($value) || ! filter_var($value, FILTER_VALIDATE_URL) || str_contains(rawurldecode($value), $token)
            || str_contains(strtolower(rawurldecode($value)), 'access_token')) {
            return null;
        }
        $pattern = $permalink ? '~^https://(?:www\.)?instagram\.com/(?:p|reels?|tv)/[a-z0-9_-]+/?(?:\?.*)?$~iD' : '~^https://[a-z0-9.-]+\.(?:cdninstagram\.com|fbcdn\.net)/~i';

        return preg_match($pattern, $value) ? $value : null;
    }
}
