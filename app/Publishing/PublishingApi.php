<?php

namespace App\Publishing;

use App\Models\InstagramAccount;
use App\Models\InstagramPublication;
use App\Models\PublicationAsset;
use App\Services\Instagram\InstagramCapabilities;
use App\Services\Instagram\InstagramCredentials;
use App\Services\Instagram\MetaClient;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PublishingApi
{
    public function __construct(private MetaClient $client) {}

    public function capabilities(InstagramAccount $a): array
    {
        abort_unless($a->connectionStatus() === 'connected' && config('services.instagram.version') === 'v24.0', 422, 'Check the connection and supported Graph version (v24.0).');
        $fb = InstagramCredentials::facebookGraph($a);
        $id = $a->instagram_user_id;
        abort_unless($fb || $a->provider === 'instagram', 422, 'Unknown connection.');
        try {
            if ($fb) {
                abort_unless($a->unified_login ? InstagramCapabilities::allows($a, 'publishing') : $a->getRawOriginal('publishing_token'), 422, 'Reconnect Facebook with instagram_content_publish access.');
                $profile = $this->client->publishing($a, $id, ['fields' => 'id,username']);
                abort_unless((string) ($profile['id'] ?? '') === $id && is_string($profile['username'] ?? null) && trim($profile['username']) !== '', 422, 'Verify the connected professional account.');
                // Facebook Login does not expose account_type here. Meta enforces Story eligibility.
                $canPublishStories = true;
            } else {
                $profile = $this->client->publishing($a, 'me', ['fields' => 'user_id,account_type']);
                $type = $profile['account_type'] ?? null;
                abort_unless((string) ($profile['user_id'] ?? '') === $id && in_array($type, ['BUSINESS', 'MEDIA_CREATOR', 'CREATOR'], true), 422, 'Verify the connected professional account.');
                $canPublishStories = $type === 'BUSINESS';
            }

            // The publishing-limit edge requires content publishing permission on both providers.
            $quota = $this->client->publishing($a, $id.'/content_publishing_limit', ['fields' => 'config,quota_usage'])['data'][0] ?? [];
            $used = $quota['quota_usage'] ?? null;
            $total = $quota['config']['quota_total'] ?? null;
            abort_unless(is_int($used) && $used >= 0 && is_int($total) && $total > 0, 502, 'Unable to verify the publishing limit.');
            $types = ['post', 'reel', 'carousel'];
            if ($canPublishStories) {
                $types[] = 'story';
            }

            return compact('types', 'used', 'total') + ['username' => $a->username, 'identity' => $a->provider.':'.$id.':'.$a->publishing_epoch, 'video_mb' => config('publishing.video_mb'), 'image_mb' => min(8, config('publishing.image_mb'))];
        } catch (VerificationFailed) {
            throw new HttpException(422, 'Verify the connected account and publishing permissions.');
        }
    }

    public function check(InstagramAccount $a, InstagramPublication $p): void
    {
        $limits = $this->capabilities($a);
        abort_unless(in_array($p->type, $limits['types'], true), 422, 'Unsupported account or format.');
        abort_if($limits['used'] >= $limits['total'], 422, 'Publishing limit reached. Retry after quota resets.');
    }

    public function create(InstagramAccount $a, InstagramPublication $p, ?PublicationAsset $asset): string
    {
        $data = [];
        if ($asset) {
            $url = URL::temporarySignedRoute('publication.file', now()->addMinutes(30), ['asset' => $asset->id, 'attempt' => $p->attempt]);
            abort_unless(str_starts_with($url, 'https://'), 422, 'Configure the HTTPS API URL.');
            $video = $asset->kind === 'video';
            $data[$video ? 'video_url' : 'image_url'] = $url;
            if ($p->type === 'carousel') {
                $data['is_carousel_item'] = 'true';
                if ($video) {
                    $data['media_type'] = 'VIDEO';
                }
            } elseif ($p->type === 'reel') {
                $data['media_type'] = 'REELS';
            } elseif ($p->type === 'story') {
                $data['media_type'] = 'STORIES';
            }
        } else {
            $data = ['media_type' => 'CAROUSEL', 'children' => $p->assets->pluck('container_id')->implode(',')];
        }
        if ($p->caption !== null && ($p->type !== 'carousel' || ! $asset) && $p->type !== 'story') {
            $data['caption'] = $p->caption;
        }

        return $this->identifier($this->client->publishing($a, $a->instagram_user_id.'/media', $data));
    }

    public function status(InstagramAccount $a, string $container): string
    {
        return $this->client->publishing($a, $container, ['fields' => 'status_code'])['status_code'] ?? 'UNKNOWN';
    }

    public function publish(InstagramAccount $a, string $container): string
    {
        return $this->identifier($this->client->publishing($a, $a->instagram_user_id.'/media_publish', ['creation_id' => $container]));
    }

    private function identifier(#[\SensitiveParameter] array $result): string
    {
        $id = $result['id'] ?? null;
        abort_unless((is_string($id) || is_int($id)) && preg_match('/^[1-9][0-9]{0,31}$/D', (string) $id), 502, 'Invalid publication response.');

        return (string) $id;
    }
}
