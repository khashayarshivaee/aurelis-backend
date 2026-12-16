<?php

namespace App\Services\Instagram;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class MediaStream
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, no-transform',
        'X-Content-Type-Options' => 'nosniff',
        'X-Accel-Buffering' => 'no',
    ];

    public function __construct(private MetaCdn $cdn) {}

    private function slot(string $scope, int $limit): ?Lock
    {
        for ($i = 0; $i < $limit; $i++) {
            $lock = Cache::lock("instagram-stream:$scope:$i", 180);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    private function error(int $status, array $extra = []): Response
    {
        return new Response('', $status, self::HEADERS + $extra);
    }

    private function validRange(string $range): bool
    {
        if (! preg_match('/^bytes=(\d{0,18})-(\d{0,18})$/D', $range, $match)) {
            return false;
        }
        [, $first,$last] = $match;

        return $first === '' ? (int) $last > 0 : ($last === '' || (int) $first <= (int) $last);
    }

    private function headers(ResponseInterface $upstream, bool $video, ?string $range): ?array
    {
        $type = strtolower(trim(explode(';', $upstream->getHeaderLine('Content-Type'))[0]));
        $allowed = $video ? ['video/mp4', 'video/webm', 'video/quicktime'] : ['image/jpeg', 'image/webp', 'image/png', 'image/avif', 'image/gif'];
        $length = $upstream->getHeaderLine('Content-Length');
        if (! in_array($type, $allowed, true) || ! in_array($upstream->getHeaderLine('Content-Encoding'), ['', 'identity'], true)
            || ($length !== '' && ! preg_match('/^[0-9]{1,18}$/D', $length))) {
            return null;
        }
        $headers = self::HEADERS + ['Content-Type' => $type];
        if ($upstream->getStatusCode() === 206) {
            $contentRange = $upstream->getHeaderLine('Content-Range');
            if ($range === null || ! preg_match('/^bytes (\d{1,18})-(\d{1,18})\/(\d{1,18})$/D', $contentRange, $parts)) {
                return null;
            }
            [, $start,$end,$size] = array_map('intval', $parts);
            [$first,$last] = explode('-', substr($range, 6));
            $expectedStart = $first === '' ? max(0, $size - (int) $last) : (int) $first;
            $expectedEnd = $first === '' || $last === '' ? $size - 1 : min($size - 1, (int) $last);
            if ($start !== $expectedStart || $end < $start || $end > $expectedEnd || ($length !== '' && (int) $length !== $end - $start + 1)) {
                return null;
            }
            $length = (string) ($end - $start + 1);
            $headers['Content-Range'] = $contentRange;
            $headers['Accept-Ranges'] = 'bytes';
        } elseif ($upstream->getHeaderLine('Accept-Ranges') === 'bytes') {
            $headers['Accept-Ranges'] = 'bytes';
        }
        if ($length !== '') {
            $headers['Content-Length'] = $length;
        }

        return $headers;
    }

    public function respond(Request $request, #[SensitiveParameter] string $url, bool $video, ?int $maxBytes = null): Response
    {
        $range = $request->header('Range');
        if ($range !== null && (! $this->validRange($range) || count($request->headers->all('range')) !== 1)) {
            return $this->error(416);
        }
        $user = $this->slot('user:'.$request->user()->getAuthIdentifier(), (int) config('services.instagram.proxy_user_streams'));
        $global = null;
        $body = null;
        $streaming = false;
        try {
            if (! $user || ! ($global = $this->slot('global', (int) config('services.instagram.proxy_streams')))) {
                return $this->error(429, ['Retry-After' => '2']);
            }
            $upstream = $this->cdn->open($url, $range, $request->isMethod('HEAD'));
            $body = $upstream->getBody();
            $status = $upstream->getStatusCode();
            if ($status === 416) {
                $value = $upstream->getHeaderLine('Content-Range');

                return $this->error(416, preg_match('/^bytes \*\/\d{1,18}$/D', $value) ? ['Content-Range' => $value] : []);
            }
            if (in_array($status, [401, 403, 404, 410], true)) {
                return $this->error(410);
            }
            if ($status === 429) {
                return $this->error(503, ['Retry-After' => '60']);
            }
            if (! in_array($status, [200, 206], true) || ! ($headers = $this->headers($upstream, $video, $range))) {
                return $this->error(502);
            }
            $length = $headers['Content-Length'] ?? null;
            if ($maxBytes !== null) {
                $total = isset($headers['Content-Range']) ? explode('/', $headers['Content-Range'])[1] : $length;
                if (! $length || (int) $total > $maxBytes) {
                    return $this->error(413);
                }
            }
            if ($request->isMethod('HEAD')) {
                return new Response('', $status, $headers);
            }
            $response = new StreamedResponse(function () use ($body, $user, $global, $maxBytes, $length) {
                $previous = ignore_user_abort(true);
                try {
                    $this->copy($body, $maxBytes === null ? PHP_INT_MAX : (int) $length);
                } catch (Throwable) {
                    // Once headers are committed, end a broken transfer without appending diagnostics.
                } finally {
                    $body->close();
                    $global->release();
                    $user->release();
                    ignore_user_abort((bool) $previous);
                }
            }, $status, $headers);
            $streaming = true;

            return $response;
        } catch (Throwable) {
            return $this->error(502);
        } finally {
            if (! $streaming) {
                $body?->close();
                $global?->release();
                $user?->release();
            }
        }
    }

    private function copy(StreamInterface $body, int $remaining): void
    {
        $deadline = hrtime(true) + 120_000_000_000;
        while ($remaining > 0 && ! $body->eof() && ! connection_aborted() && hrtime(true) < $deadline) {
            $chunk = $body->read(min(65536, $remaining));
            $remaining -= strlen($chunk);
            if ($chunk === '') {
                break;
            }
            echo $chunk;
            if (PHP_SAPI !== 'cli') {
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            }
        }
    }
}
