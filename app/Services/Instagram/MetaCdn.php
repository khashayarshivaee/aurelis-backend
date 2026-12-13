<?php

namespace App\Services\Instagram;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;

class MetaCdn
{
    public function open(#[SensitiveParameter] string $url, ?string $range, bool $head): ResponseInterface
    {
        // Match the complete authority before any DNS lookup. Reject credentials, ports and fragments.
        if (strlen($url) > 16384 || preg_match('/[\x00-\x20\x7f\\\\#]/', $url)
            || ! preg_match('~\Ahttps://((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:cdninstagram\.com|fbcdn\.net))(/.*)\z~iD', $url, $parts)
            || str_contains(strtolower(rawurldecode($url)), 'access_token')) {
            throw new RuntimeException;
        }
        [, $host,$path] = $parts;
        $addresses = $this->resolve($host);
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
                || (int) explode('.', $address)[0] >= 224) {
                throw new RuntimeException;
            }
        }
        if (! $addresses) {
            throw new RuntimeException;
        }
        // Connect to the checked IP, keeping the CDN hostname for Host, TLS peer verification and SNI.
        $options = [
            'ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true],
            'http' => ['method' => $head ? 'HEAD' : 'GET', 'timeout' => 5, 'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true,
                'header' => array_filter(['Host: '.$host, 'Accept-Encoding: identity', 'Connection: close', $range ? 'Range: '.$range : null])],
        ];

        return $this->fetch('https://'.$addresses[0].$path, $options);
    }

    protected function resolve(string $host): array
    {
        return gethostbynamel($host.'.') ?: [];
    }

    protected function fetch(#[SensitiveParameter] string $target, array $options): ResponseInterface
    {
        $stream = @fopen($target, 'rb', false, stream_context_create($options));
        if (! $stream) {
            throw new RuntimeException;
        }
        stream_set_timeout($stream, 15);
        $lines = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $status = array_shift($lines);
        if (! is_string($status) || ! preg_match('~^HTTP/1\.[01] ([0-9]{3})\b~', $status, $matches)) {
            fclose($stream);
            throw new RuntimeException;
        }
        $headers = [];
        foreach ($lines as $line) {
            if (preg_match('/^(content-type|content-length|content-range|content-encoding|accept-ranges):\s*(.*)$/iD', $line, $header)) {
                $headers[strtolower($header[1])][] = $header[2];
            }
        }

        return new Response((int) $matches[1], $headers, Utils::streamFor($stream));
    }
}
